<?php

namespace App\Jobs;

use App\Mail\TripNoticeMail;
use App\Models\MailSetting;
use App\Models\TripNoticeDelivery;
use App\Services\Mail\CrmMailer;
use App\Services\WhatsApp\ZohoWhatsApp;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

/**
 * One message of a notice. Tried once: repeating by itself could send the same WhatsApp twice, so staff retry the
 * failed ones from the check-in page.
 */
class SendTripNotice implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public TripNoticeDelivery $delivery) {}

    public function handle(CrmMailer $mailer, ZohoWhatsApp $whatsApp): void
    {
        $delivery = $this->delivery->refresh();
        if ($delivery->status !== TripNoticeDelivery::PENDING) {
            return;
        }

        $notice = $delivery->notice;
        $first = Str::before(trim($delivery->full_name), ' ') ?: $delivery->full_name;

        try {
            $id = null;
            if ($delivery->channel === TripNoticeDelivery::WHATSAPP) {
                $id = $whatsApp->send($delivery->address, $first, $notice->activity_name, $notice->message);
            } else {
                $mailer->for(MailSetting::PROFILE_TRANSACTIONAL)->to($delivery->address)->send(new TripNoticeMail($notice, $first));
            }
            $delivery->update(['status' => TripNoticeDelivery::SENT, 'provider_id' => $id, 'error' => null, 'sent_at' => now()]);
        } catch (Throwable $e) {
            $this->failed($e);
        }
    }

    public function failed(?Throwable $e): void
    {
        $this->delivery->update(['status' => TripNoticeDelivery::FAILED, 'error' => Str::limit($e?->getMessage() ?? 'No se pudo enviar.', 480)]);
    }
}
