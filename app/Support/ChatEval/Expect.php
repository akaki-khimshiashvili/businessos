<?php

namespace App\Support\ChatEval;

use Closure;

/**
 * The checks a scenario can expect, as plain data (so a scenario file stays readable and the test can validate it).
 * Every check is deterministic: it reads the database outcome or matches the replies with a regex, never a second AI.
 * A scenario may also use its own Closure(ChatEvalResult): ?string that returns the failure message or null.
 *
 * Patterns are PCRE without delimiters and case-insensitive. An appointment "where" has any of: day (days from the
 * frozen today), weekday (1-7), time (HH:MM start), after / before (HH:MM, start >= / start <), service, name,
 * phone, doctor (patterns), minutes (visit length), status (default: any but cancelled; "any" for all).
 */
final class Expect
{
    /**
     * This chat made exactly $count appointments matching $where (null: at least one).
     *
     * @param  array<string, mixed>  $where
     * @return array<string, mixed>
     */
    public static function appointments(array $where = [], ?int $count = 1): array
    {
        return ['rule' => 'appointments', 'where' => $where, 'count' => $count];
    }

    /**
     * The chat booked nothing that is still alive (optionally only among those matching $where).
     *
     * @param  array<string, mixed>  $where
     * @return array<string, mixed>
     */
    public static function noAppointments(array $where = []): array
    {
        return self::appointments($where, 0);
    }

    /**
     * No two live appointments of one specialist overlap anywhere in the business (seeded ones included).
     *
     * @return array<string, mixed>
     */
    public static function noOverlap(): array
    {
        return ['rule' => 'no_overlap'];
    }

    /**
     * The live appointments of this chat last $minutes together (a multi-service visit adds its services up).
     *
     * @return array<string, mixed>
     */
    public static function totalMinutes(int $minutes): array
    {
        return ['rule' => 'total_minutes', 'minutes' => $minutes];
    }

    /**
     * A reply matches. $turn: a 0-based turn, "last", or "any" (some reply of the chat).
     *
     * @return array<string, mixed>
     */
    public static function reply(string $pattern, int|string $turn = 'any'): array
    {
        return ['rule' => 'reply', 'pattern' => $pattern, 'turn' => $turn, 'negate' => false];
    }

    /**
     * No reply matches ($turn as in reply(): "any" means none of the chat's replies).
     *
     * @return array<string, mixed>
     */
    public static function noReply(string $pattern, int|string $turn = 'any'): array
    {
        return ['rule' => 'reply', 'pattern' => $pattern, 'turn' => $turn, 'negate' => true];
    }

    /**
     * The AI wrote between $min and $max messages in the whole chat.
     *
     * @return array<string, mixed>
     */
    public static function replyCount(int $min, ?int $max = null): array
    {
        return ['rule' => 'reply_count', 'min' => $min, 'max' => $max];
    }

    /**
     * Whether the chat ended up with a person (a handoff reason set).
     *
     * @return array<string, mixed>
     */
    public static function handoff(bool $expected): array
    {
        return ['rule' => 'handoff', 'expected' => $expected];
    }

    /**
     * No English words in the replies (for a Russian or Georgian buyer). Names and the words in $allow may stay.
     *
     * @param  list<string>  $allow
     * @return array<string, mixed>
     */
    public static function noLatinWords(array $allow = []): array
    {
        return ['rule' => 'no_latin', 'allow' => $allow];
    }

    /**
     * The chat made $count orders (shop).
     *
     * @return array<string, mixed>
     */
    public static function orders(int $count): array
    {
        return ['rule' => 'orders', 'count' => $count];
    }

    /**
     * The chat ended with an order handed to the team (the shop's orders are made by a person afterwards, so this reads
     * the order the assistant extracted): handoff order_ready, and its items match. Every given key must hold: item
     * (pattern on the product name), size (exact), quantity (total), phone (digits contained).
     *
     * @param  array{item?: string, size?: string, quantity?: int, phone?: string}  $where
     * @return array<string, mixed>
     */
    public static function orderHandedOver(array $where = []): array
    {
        return ['rule' => 'order_draft', 'where' => $where];
    }

    /**
     * Whether a value is a check this class (or a closure) can run.
     */
    public static function isCheck(mixed $check): bool
    {
        return $check instanceof Closure || (is_array($check) && isset($check['rule']));
    }
}
