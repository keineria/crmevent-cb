<?php

namespace App\Services\Mail;

use App\Models\AppSetting;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Bounces, spam complaints and unsubscribes that the mail provider reports after a message left the CRM.
 *
 * A hard bounce takes the address out of every broadcast until someone corrects it; a complaint or an unsubscribe
 * at the provider counts as an unsubscribe here. Understands the two Zoho services the CRM sends with:
 * Zoho Campaigns Email API ({action, actionType, data: [{contact_email, bounce_type, bounce_reason}]}) and
 * Zoho CPaaS ({event_name: ["hardbounce"], event_message: [{email_info, event_data: [{details: [{bounced_recipient}]}]}]}).
 */
class MailEvents
{
    public const HARD = 'hard';

    public const SOFT = 'soft';

    public const COMPLAINT = 'complaint';

    public const UNSUBSCRIBE = 'unsubscribe';

    private const TOKEN_SETTING = 'mail.webhook_token';

    /** Secret part of the address the provider posts to; created the first time it is needed. */
    public static function token(): string
    {
        $token = AppSetting::get(self::TOKEN_SETTING);
        if (! $token) {
            $token = Str::random(48);
            AppSetting::put(self::TOKEN_SETTING, $token);
        }

        return $token;
    }

    public static function url(): string
    {
        return route('api.webhooks.mail', self::token());
    }

    /**
     * The posted event, sent either as JSON or as JSON inside a form field.
     *
     * @return array<string, mixed>
     */
    public static function payload(Request $request): array
    {
        $body = json_decode($request->getContent(), true);
        if (is_array($body)) {
            return $body;
        }

        foreach ($request->request->all() as $value) {
            $decoded = is_string($value) ? json_decode($value, true) : null;
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array{type: string, email: string, reason: string|null}>
     */
    public function parse(array $payload): array
    {
        $events = isset($payload['event_name']) || isset($payload['event_message'])
            ? $this->parseCpaas($payload)
            : $this->parseCampaigns($payload);

        return array_values(array_filter($events, fn ($e) => $e['type'] !== null && filter_var($e['email'], FILTER_VALIDATE_EMAIL)));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return int events that matched something in the CRM
     */
    public function handle(array $payload): int
    {
        $applied = 0;
        foreach ($this->parse($payload) as $event) {
            $applied += $this->apply($event['type'], Str::lower($event['email']), $event['reason']) ? 1 : 0;
        }

        return $applied;
    }

    private function apply(string $type, string $email, ?string $reason): bool
    {
        $contact = Contact::where('email', $email)->first();

        // The provider does not say which campaign it was: it is the last one sent to that address.
        $recipient = CampaignRecipient::where('email', $email)->where('status', CampaignRecipient::SENT)
            ->where('sent_at', '>=', now()->subDays(7))->latest('sent_at')->first();

        if (in_array($type, [self::HARD, self::SOFT], true)) {
            $recipient?->update([
                'bounced_at' => now(),
                // A later hard bounce wins over an earlier soft one, never the other way round.
                'bounce_type' => $recipient->bounce_type === self::HARD ? self::HARD : $type,
                'error' => Str::limit($reason ?: 'El correo rebotó.', 500, ''),
            ]);
        }

        if ($type === self::HARD && $contact && ! $contact->bounced_at) {
            $contact->forceFill(['bounced_at' => now(), 'bounce_reason' => $reason ? Str::limit($reason, 295) : null])->save();
        }
        if (in_array($type, [self::COMPLAINT, self::UNSUBSCRIBE], true)) {
            $contact?->unsubscribe();
        }

        return $contact !== null || $recipient !== null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array{type: string|null, email: string, reason: string|null}>
     */
    private function parseCampaigns(array $payload): array
    {
        $action = $this->text($payload['actionType'] ?? null).' '.$this->text($payload['action'] ?? null);

        return array_map(fn (array $row) => [
            'type' => $this->type($this->text($row['bounce_type'] ?? null).' '.$action),
            'email' => trim((string) ($row['contact_email'] ?? $row['email'] ?? '')),
            'reason' => $this->reason($row['bounce_reason'] ?? null, $row['bounce_code'] ?? null),
        ], array_values(array_filter((array) ($payload['data'] ?? []), 'is_array')));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array{type: string|null, email: string, reason: string|null}>
     */
    private function parseCpaas(array $payload): array
    {
        $name = $this->text($payload['event_name'] ?? null);
        $events = [];

        foreach (array_filter((array) ($payload['event_message'] ?? []), 'is_array') as $message) {
            $recipients = array_map(
                fn ($to) => is_array($to) ? (string) ($to['email_address']['address'] ?? $to['address'] ?? '') : '',
                array_filter((array) ($message['email_info']['to'] ?? []), 'is_array'),
            );

            foreach (array_filter((array) ($message['event_data'] ?? []), 'is_array') as $data) {
                $type = $this->type($this->text($data['object'] ?? null).' '.$name);
                $details = array_filter((array) ($data['details'] ?? []), 'is_array') ?: [[]];

                foreach ($details as $detail) {
                    $reason = $this->reason($detail['diagnostic_message'] ?? $detail['reason'] ?? null);
                    foreach (isset($detail['bounced_recipient']) ? [(string) $detail['bounced_recipient']] : $recipients as $email) {
                        $events[] = ['type' => $type, 'email' => trim($email), 'reason' => $reason];
                    }
                }
            }
        }

        return $events;
    }

    /** "hardBounce", "hard bounce", "hardbounce", "fbl_complaint", "spam"… */
    private function type(string $name): ?string
    {
        return match (true) {
            str_contains($name, 'hard') => self::HARD,
            str_contains($name, 'soft') => self::SOFT,
            str_contains($name, 'complaint'), str_contains($name, 'spam'), str_contains($name, 'feedback') => self::COMPLAINT,
            str_contains($name, 'unsub') => self::UNSUBSCRIBE,
            default => null,
        };
    }

    private function text(mixed $value): string
    {
        return Str::lower(implode(' ', array_filter((array) $value, 'is_string')));
    }

    private function reason(mixed ...$parts): ?string
    {
        return trim(implode(' ', array_filter($parts, fn ($p) => is_string($p) || is_int($p)))) ?: null;
    }
}
