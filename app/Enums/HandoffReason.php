<?php

namespace App\Enums;

/**
 * Why the AI assistant passed a chat to a person.
 */
enum HandoffReason: string
{
    /** The buyer asked for a person ("operator", "ადამიანთან"). */
    case Requested = 'requested';

    /** The order details are complete: a person confirms the order. */
    case OrderReady = 'order_ready';

    /** Returns, exchanges and complaints are always for people. */
    case Return = 'return';

    /** The AI could not tell what the buyer wants. */
    case Unsure = 'unsure';

    /** Someone on the team answered or pressed "Take over". */
    case TakenOver = 'taken_over';

    /** The AI's reply could not be delivered. */
    case Failed = 'failed';

    /** The assistant reached its reply limit for this buyer (per chat session or per day): the owner answers from here. */
    case TooManyMessages = 'message_limit';

    /** The shop used up its AI replies: the assistant stops at once (with a short note to a buyer it was already talking to). */
    case AllowanceUsed = 'ai_allowance';

    /** A comment under a post: the assistant only answers direct messages, so a person answers it (until the buyer writes in DMs). */
    case Comment = 'comment';

    /** A clinic's patient did not agree to the AI assistant reading their messages (said no, or never answered). */
    case NoConsent = 'no_consent';

    /** A clinic's patient asked for their data to be deleted: only the owner does that. */
    case DeleteData = 'delete_data';

    /**
     * English label for the team (translation key).
     */
    public function label(): string
    {
        return match ($this) {
            self::Requested => 'Asked for a person',
            self::OrderReady => 'Order ready to confirm',
            self::Return => 'Return or problem',
            self::Unsure => 'Operator needed for this chat',
            self::TakenOver => 'Taken over',
            self::Failed => 'AI reply failed',
            self::Comment => 'Comment under a post',
            self::TooManyMessages => 'AI reply limit reached',
            self::AllowanceUsed => 'AI replies for this month are used up',
            self::NoConsent => 'Did not agree to AI',
            self::DeleteData => 'Asked to delete their data',
        };
    }

    /**
     * What the assistant tells the buyer when it hands over (translation key, sent in the buyer's language). Null: say nothing.
     */
    public function buyerMessage(): ?string
    {
        return match ($this) {
            self::Requested => 'Of course! I have passed the chat to our team, a person will answer you soon.',
            self::OrderReady => 'Thank you! Someone from our team will confirm your order shortly.',
            self::Return => 'I am sorry to hear that. I have passed this to our team, they will help you shortly.',
            self::Unsure => 'Let me pass this to our team so they can answer you properly.',
            self::TooManyMessages => 'I have passed the chat to our team, a person will answer you soon.',
            self::TakenOver, self::Failed, self::Comment, self::AllowanceUsed, self::NoConsent, self::DeleteData => null,
        };
    }
}
