<?php

namespace App\Services\Comments;

/**
 * What to send to someone who commented: the words, ready to go, or that the AI assistant writes them.
 */
final readonly class CommentAnswer
{
    public const TEMPLATE = 'template';

    /** The comment is about a product, and it is not clear which. */
    public const WHICH_ITEM = 'which_item';

    public const AI = 'ai';

    /**
     * @param  list<string>  $titles  The owner's answers it was put together from
     */
    public function __construct(public string $kind, public ?string $text = null, public array $titles = []) {}
}
