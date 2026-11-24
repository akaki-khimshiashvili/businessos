<?php

namespace App\Http\Controllers;

use App\Enums\ChannelProvider;
use App\Jobs\ProcessMetaWebhook;
use App\Services\Channels\MetaClient;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Meta's webhook endpoint for Messenger and Instagram messages (public, no session, no CSRF).
 *
 * - GET: the one-time check when the webhook is set up in the Meta dashboard (echo the challenge).
 * - POST: new messages. Accepted only with a valid X-Hub-Signature-256 (HMAC-SHA256 of the raw body with the app secret),
 *   then queued; Meta gets its 200 straight away.
 */
class MetaWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $token = (string) config('services.meta.webhook_verify_token');

        if ($request->query('hub_mode') !== 'subscribe' || $token === '' || ! hash_equals($token, (string) $request->query('hub_verify_token'))) {
            return response('Forbidden', 403);
        }

        return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request, MetaClient $meta): Response
    {
        $body = $request->getContent();
        $payload = json_decode($body, true);
        $provider = is_array($payload) ? ChannelProvider::fromWebhookObject((string) ($payload['object'] ?? '')) : null;

        if ($provider === null) {
            // Not a messaging webhook we use: acknowledge so Meta does not keep retrying it.
            return response('', 200);
        }

        $secret = $meta->appSecret($provider);
        $signature = (string) $request->header('X-Hub-Signature-256');

        if ($secret === null || ! hash_equals('sha256='.hash_hmac('sha256', $body, $secret), $signature)) {
            return response('Invalid signature', 403);
        }

        ProcessMetaWebhook::dispatch($payload);

        return response('', 200);
    }
}
