<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Services\Mail\MailEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Where the mail provider reports bounces and complaints. The secret in the address is the only key.
 */
class MailWebhookController extends Controller
{
    public function __invoke(Request $request, string $token, MailEvents $events): JsonResponse
    {
        abort_unless(hash_equals(MailEvents::token(), $token), 404);

        $payload = MailEvents::payload($request);
        $applied = $events->handle($payload);

        if (! $applied && $payload) {
            // Only the shape: the values carry people's addresses.
            Log::info('Evento de correo sin efecto', ['claves' => array_keys($payload), 'evento' => $payload['event_name'] ?? $payload['action'] ?? null]);
        }

        // Always 200: providers send a test event when saving the address, and turn it off after errors.
        return response()->json(['ok' => true, 'applied' => $applied]);
    }
}
