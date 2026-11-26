<?php

namespace App\Http\Controllers;

use App\Models\ChannelConnection;
use App\Models\DataDeletionRequest;
use App\Models\Scopes\ShopScope;
use App\Services\Channels\MetaClient;
use App\Services\Channels\MetaSignedRequest;
use App\Services\Health\Alerter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Meta's two account callbacks, set in the Meta app under "Facebook Login → Settings" and "App settings → Basic":
 *
 * - Deauthorize: someone removed the app from their Facebook / Instagram account. Their connections stop being used
 *   and their access tokens are forgotten.
 * - Data deletion: they asked for their data to be deleted. Their connections (the account ids, names and tokens Meta
 *   gave the app) are deleted, and Meta gets a confirmation code and a page to check the status.
 *
 * Chats with buyers stay with the shop: they are the shop's records, not data about the person who connected the
 * account (see the Privacy Policy, "Facebook and Instagram").
 */
class MetaAccountController extends Controller
{
    public function deauthorize(Request $request, MetaClient $meta): JsonResponse
    {
        $payload = MetaSignedRequest::parse($request->input('signed_request'), $meta->appSecret());

        if ($payload === null) {
            return response()->json(['error' => 'Invalid signed request'], 403);
        }

        foreach (ChannelConnection::withoutGlobalScope(ShopScope::class)->where('meta_user_id', (string) $payload['user_id'])->get() as $connection) {
            app(Alerter::class)->raise("channel.{$connection->external_id}", 'warning', "A shop removed BusinessOS from {$connection->provider->value}",
                "{$connection->name}: messages stop arriving until the owner connects the account again.", [], $connection->shop_id, remindAfterMinutes: 60 * 24);
        }

        $count = ChannelConnection::withoutGlobalScope(ShopScope::class)
            ->where('meta_user_id', (string) $payload['user_id'])
            ->update([
                'access_token' => null,
                'status' => ChannelConnection::STATUS_ERROR,
                'last_error' => __('Access was removed in Facebook or Instagram. Connect the account again to keep receiving messages.'),
                'updated_at' => now(),
            ]);

        Log::info('Meta deauthorized the app', ['connections' => $count]);

        return response()->json(['success' => true]);
    }

    public function deletion(Request $request, MetaClient $meta): JsonResponse
    {
        $payload = MetaSignedRequest::parse($request->input('signed_request'), $meta->appSecret());

        if ($payload === null) {
            return response()->json(['error' => 'Invalid signed request'], 403);
        }

        $deletion = DB::transaction(function () use ($payload): DataDeletionRequest {
            $deleted = ChannelConnection::withoutGlobalScope(ShopScope::class)->where('meta_user_id', (string) $payload['user_id'])->delete();

            return DataDeletionRequest::create([
                'confirmation_code' => Str::upper(Str::random(16)),
                'meta_user_id' => (string) $payload['user_id'],
                'connections_deleted' => $deleted,
                'completed_at' => now(),
                'created_at' => now(),
            ]);
        });

        return response()->json([
            'url' => route('legal.data-deletion', ['code' => $deletion->confirmation_code]),
            'confirmation_code' => $deletion->confirmation_code,
        ]);
    }
}
