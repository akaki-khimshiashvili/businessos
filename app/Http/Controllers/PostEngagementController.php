<?php

namespace App\Http\Controllers;

use App\Enums\ChannelProvider;
use App\Models\ChannelConnection;
use App\Models\ChatConversation;
use App\Models\Post;
use App\Services\Channels\MetaApiException;
use App\Services\Comments\CommentMessenger;
use App\Services\Posts\PostEngagement;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * One opened post on the shop's Instagram account or Facebook Page: its media and comments, and what is done with them.
 */
class PostEngagementController extends Controller
{
    /** Meta's ids are digits and underscores; a demo account's have letters, dashes and colons. */
    private const ID = 'regex:/^[A-Za-z0-9_:-]+$/';

    public function __construct(private PostEngagement $engagement, private CommentMessenger $messenger) {}

    public function show(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Post::class);

        [$connection, $postId, $data] = $this->target($request, ['after' => ['nullable', 'string', 'max:500']]);
        $after = $data['after'] ?? null;

        return $this->attempt($connection, function () use ($connection, $postId, $after): array {
            $comments = $this->comments($connection, $postId, $after);

            // Later pages bring only more comments.
            return $after === null ? $this->engagement->details($connection, $postId) + $comments : $comments;
        });
    }

    public function update(Request $request): JsonResponse
    {
        Gate::authorize('create', Post::class);

        [$connection, $postId, $data] = $this->target($request, [
            'liked' => ['sometimes', 'boolean'],
            'commentsEnabled' => ['sometimes', 'boolean'],
            'caption' => ['sometimes', 'string', 'max:'.Post::MAX_CAPTION],
        ]);
        $changes = array_intersect_key($data, ['liked' => true, 'commentsEnabled' => true, 'caption' => true]);

        foreach (['liked', 'commentsEnabled'] as $flag) {
            if (isset($changes[$flag])) {
                $changes[$flag] = (bool) $changes[$flag];
            }
        }

        return $this->attempt($connection, function () use ($connection, $postId, $changes): array {
            $this->engagement->changePost($connection, $postId, $changes);

            return ['ok' => true];
        });
    }

    public function destroy(Request $request): JsonResponse
    {
        // Like taking a post off the list: only someone allowed to delete.
        Gate::authorize('deleteAny', Post::class);

        [$connection, $postId] = $this->target($request);

        return $this->attempt($connection, function () use ($connection, $postId): array {
            $this->engagement->deletePost($connection, $postId);

            return ['ok' => true];
            // Meta lets apps delete only some posts, whatever the login allows: reconnecting would not help.
        }, refused: $connection->provider === ChannelProvider::Facebook
            ? __('Facebook did not let BusinessOS delete this post. Open it on Facebook and delete it there.')
            : __('Instagram did not let BusinessOS delete this post. Open it on Instagram and delete it there.'));
    }

    public function storeComment(Request $request): JsonResponse
    {
        Gate::authorize('create', Post::class);

        [$connection, $postId, $data] = $this->target($request, [
            'comment' => ['nullable', 'string', 'max:100', self::ID],
            'message' => ['required', 'string', 'max:2000'],
        ]);

        return $this->attempt($connection, function () use ($connection, $postId, $data): array {
            $this->engagement->comment($connection, $postId, $data['comment'] ?? null, trim($data['message']));

            return $this->comments($connection, $postId);
        });
    }

    /**
     * A direct message to whoever wrote the comment.
     */
    public function messageCommenter(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Post::class);
        Gate::authorize('create', ChatConversation::class);

        [$connection, $postId, $data] = $this->target($request, [
            'comment' => ['required', 'string', 'max:100', self::ID],
            'message' => ['required', 'string', 'max:1000'],
        ]);

        return $this->attempt($connection, function () use ($request, $connection, $postId, $data): array {
            $this->messenger->send($connection, $postId, $data['comment'], trim($data['message']), $request->user());

            return $this->comments($connection, $postId);
        });
    }

    public function updateComment(Request $request): JsonResponse
    {
        Gate::authorize('create', Post::class);

        [$connection, $postId, $data] = $this->target($request, [
            'comment' => ['required', 'string', 'max:100', self::ID],
            'hidden' => ['sometimes', 'boolean'],
            'liked' => ['sometimes', 'boolean'],
        ]);

        return $this->attempt($connection, function () use ($connection, $postId, $data): array {
            $this->engagement->changeComment(
                $connection, $postId, $data['comment'],
                isset($data['hidden']) ? (bool) $data['hidden'] : null,
                isset($data['liked']) ? (bool) $data['liked'] : null,
            );

            return ['ok' => true];
        });
    }

    public function destroyComment(Request $request): JsonResponse
    {
        Gate::authorize('create', Post::class);

        [$connection, $postId, $data] = $this->target($request, ['comment' => ['required', 'string', 'max:100', self::ID]]);

        return $this->attempt($connection, function () use ($connection, $postId, $data): array {
            $this->engagement->deleteComment($connection, $postId, $data['comment']);

            return ['ok' => true];
        });
    }

    /**
     * With who was already sent a direct message, for those who work with chats.
     *
     * @return array{comments: list<array<string, mixed>>, next: string|null}
     *
     * @throws MetaApiException
     */
    private function comments(ChannelConnection $connection, string $postId, ?string $after = null): array
    {
        $page = $this->engagement->comments($connection, $postId, $after);

        return Gate::allows('viewAny', ChatConversation::class) ? [...$page, 'comments' => $this->messenger->mark($connection, $page['comments'])] : $page;
    }

    /**
     * The shop's account and the post the request is about.
     *
     * @param  array<string, array<int, mixed>>  $rules
     * @return array{0: ChannelConnection, 1: string, 2: array<string, mixed>}
     */
    private function target(Request $request, array $rules = []): array
    {
        $data = $request->validate($rules + [
            'account' => ['required', 'integer'],
            'post' => ['required', 'string', 'max:100', self::ID],
        ]);
        $connection = ChannelConnection::query()->where('status', ChannelConnection::STATUS_ACTIVE)->whereNot('provider', ChannelProvider::Whatsapp)->findOrFail($data['account']);

        return [$connection, $data['post'], $data];
    }

    /**
     * @param  Closure(): array<string, mixed>  $action
     * @param  string|null  $refused  what to say when Meta does not permit it, when a new login is not the answer
     */
    private function attempt(ChannelConnection $connection, Closure $action, ?string $refused = null): JsonResponse
    {
        try {
            return response()->json($action());
        } catch (MetaApiException $exception) {
            Log::warning('Meta refused a post action', ['account' => $connection->id, 'error' => $exception->getMessage()]);

            if ($exception->isExpiredLogin()) {
                $connection->markLoginExpired($exception->getMessage());
            }

            return response()->json(['message' => match (true) {
                $exception->isExpiredLogin() => __('The login to this account expired. Reconnect it in Connected accounts.'),
                $exception->getCode() === 403 || str_contains($exception->getMessage(), '(#10)') || str_contains($exception->getMessage(), '(#200)') => $refused ?? __('Meta does not allow this with the current login. Reconnect the account in Connected accounts, or do it in the app.'),
                default => __('Instagram or Facebook did not accept it. Try again, or do it in the app.'),
            }], 502);
        }
    }
}
