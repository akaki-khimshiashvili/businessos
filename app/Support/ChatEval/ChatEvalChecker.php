<?php

namespace App\Support\ChatEval;

use Closure;

/**
 * Runs the checks of Expect against a ChatEvalResult. Each returns null when it holds, or a short message when not.
 */
final class ChatEvalChecker
{
    public const RULES = ['appointments', 'no_overlap', 'total_minutes', 'reply', 'reply_count', 'handoff', 'no_latin', 'orders', 'order_draft'];

    private const WHERE_KEYS = ['day', 'weekday', 'time', 'after', 'before', 'service', 'name', 'phone', 'doctor', 'minutes', 'status'];

    public function run(Closure|array $check, ChatEvalResult $result): ?string
    {
        if ($check instanceof Closure) {
            return $check($result);
        }

        return match ($check['rule']) {
            'appointments' => $this->appointments($check, $result),
            'no_overlap' => $this->overlap($result),
            'total_minutes' => $this->totalMinutes($check, $result),
            'reply' => $this->reply($check, $result),
            'reply_count' => $this->replyCount($check, $result),
            'handoff' => $result->handedOff() === $check['expected']
                ? null
                : 'expected '.($check['expected'] ? 'a handoff to a person' : 'no handoff').', got '.($result->handoffReason ?? 'AI kept the chat'),
            'no_latin' => $this->latin($check, $result),
            'orders' => count($result->orders) === $check['count'] ? null : "expected {$check['count']} orders, got ".count($result->orders),
            'order_draft' => $this->orderDraft($check, $result),
            default => 'unknown rule '.$check['rule'],
        };
    }

    /**
     * Why a check is malformed, or null when it can run.
     */
    public function problem(mixed $check): ?string
    {
        if ($check instanceof Closure) {
            return null;
        }

        if (! is_array($check) || ! isset($check['rule']) || ! in_array($check['rule'], self::RULES, true)) {
            return 'not a known check';
        }

        if ($check['rule'] === 'appointments') {
            $unknown = array_diff(array_keys($check['where'] ?? []), self::WHERE_KEYS);

            if ($unknown !== []) {
                return 'unknown appointment keys: '.implode(', ', $unknown);
            }

            foreach (['service', 'name', 'phone', 'doctor'] as $key) {
                if (isset($check['where'][$key]) && $this->badPattern($check['where'][$key])) {
                    return "bad pattern in {$key}";
                }
            }
        }

        if ($check['rule'] === 'reply' && ($this->badPattern($check['pattern'] ?? null) || ! (is_int($check['turn']) || in_array($check['turn'], ['any', 'last'], true)))) {
            return 'bad reply pattern or turn';
        }

        if ($check['rule'] === 'no_latin' && ! is_array($check['allow'] ?? null)) {
            return 'allow must be a list';
        }

        return null;
    }

    private function badPattern(mixed $pattern): bool
    {
        return ! is_string($pattern) || @preg_match($this->regex($pattern), '') === false;
    }

    private function regex(string $pattern): string
    {
        return '~'.str_replace('~', '\~', $pattern).'~iu';
    }

    /**
     * @param  array<string, mixed>  $check
     */
    private function appointments(array $check, ChatEvalResult $result): ?string
    {
        $where = $check['where'] ?? [];
        $matching = array_values(array_filter($result->appointments, fn (array $row): bool => $this->matches($row, $where)));
        $count = count($matching);
        $expected = $check['count'];

        if (($expected === null && $count >= 1) || $expected === $count) {
            return null;
        }

        $wanted = $where === [] ? 'any' : json_encode($where, JSON_UNESCAPED_UNICODE);

        return 'expected '.($expected ?? 'at least 1')." appointment(s) matching {$wanted}, found {$count}; chat has: ".$this->describe($result->appointments);
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $where
     */
    private function matches(array $row, array $where): bool
    {
        $status = $where['status'] ?? null;

        if ($status === null ? $row['status'] === 'cancelled' : ($status !== 'any' && $row['status'] !== $status)) {
            return false;
        }

        foreach (['service' => 'service', 'name' => 'name', 'phone' => 'phone', 'doctor' => 'doctor'] as $key => $field) {
            if (isset($where[$key]) && preg_match($this->regex($where[$key]), (string) $row[$field]) !== 1) {
                return false;
            }
        }

        return (! isset($where['day']) || $row['day'] === $where['day'])
            && (! isset($where['weekday']) || $row['weekday'] === $where['weekday'])
            && (! isset($where['time']) || $row['time'] === $where['time'])
            && (! isset($where['after']) || $row['time'] >= $where['after'])
            && (! isset($where['before']) || $row['time'] < $where['before'])
            && (! isset($where['minutes']) || $row['minutes'] === $where['minutes']);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function describe(array $rows): string
    {
        if ($rows === []) {
            return 'nothing';
        }

        return implode('; ', array_map(fn (array $row): string => "{$row['service']} {$row['date']} {$row['time']}-{$row['end']} {$row['doctor']} / {$row['name']} {$row['phone']} [{$row['status']}]", $rows));
    }

    private function overlap(ChatEvalResult $result): ?string
    {
        $live = array_values(array_filter($result->allAppointments, fn (array $row): bool => $row['status'] !== 'cancelled'));

        foreach ($live as $i => $a) {
            foreach (array_slice($live, $i + 1) as $b) {
                if ($a['doctor_id'] === $b['doctor_id'] && $a['date'] === $b['date'] && $a['time'] < $b['end'] && $b['time'] < $a['end']) {
                    return "overlap: {$a['doctor']} {$a['date']} {$a['time']}-{$a['end']} ({$a['name']}) and {$b['time']}-{$b['end']} ({$b['name']})";
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $check
     */
    private function totalMinutes(array $check, ChatEvalResult $result): ?string
    {
        $live = array_filter($result->appointments, fn (array $row): bool => $row['status'] !== 'cancelled');
        $total = array_sum(array_column($live, 'minutes'));

        return $total === $check['minutes'] ? null : "expected {$check['minutes']} minutes booked in total, got {$total}; chat has: ".$this->describe($result->appointments);
    }

    /**
     * @param  array<string, mixed>  $check
     */
    private function reply(array $check, ChatEvalResult $result): ?string
    {
        $turn = $check['turn'];
        $pool = match (true) {
            $turn === 'any' => $result->replies(),
            $turn === 'last' => $result->turns === [] ? [] : $result->turns[array_key_last($result->turns)]['replies'],
            default => $result->turns[$turn]['replies'] ?? [],
        };
        $found = array_values(array_filter($pool, fn (string $reply): bool => preg_match($this->regex($check['pattern']), $reply) === 1));

        if ($check['negate']) {
            return $found === [] ? null : "reply (turn {$turn}) must not match /{$check['pattern']}/ but has: ".$found[0];
        }

        return $found !== [] ? null : "no reply (turn {$turn}) matches /{$check['pattern']}/";
    }

    /**
     * @param  array<string, mixed>  $check
     */
    private function replyCount(array $check, ChatEvalResult $result): ?string
    {
        $count = $result->replyCount();

        return $count >= $check['min'] && ($check['max'] === null || $count <= $check['max'])
            ? null
            : "expected {$check['min']}-".($check['max'] ?? 'any').' AI replies, got '.$count;
    }

    /**
     * @param  array<string, mixed>  $check
     */
    private function orderDraft(array $check, ChatEvalResult $result): ?string
    {
        if ($result->handoffReason !== 'order_ready' || $result->orderDraft === null) {
            return 'expected the order handed to the team (order_ready), got '.($result->handoffReason ?? 'AI kept the chat');
        }

        $where = $check['where'] ?? [];
        $items = $result->orderDraft['items'] ?? [];
        $phone = preg_replace('/\D/', '', (string) ($result->orderDraft['phone'] ?? '')) ?? '';
        $quantity = array_sum(array_map(fn (array $item): int => (int) ($item['quantity'] ?? 1), $items));
        $summary = json_encode($result->orderDraft, JSON_UNESCAPED_UNICODE);

        $matches = $items !== []
            && (! isset($where['item']) || array_filter($items, fn (array $item): bool => preg_match($this->regex($where['item']), (string) ($item['name'] ?? '')) === 1) !== [])
            && (! isset($where['size']) || array_filter($items, fn (array $item): bool => (string) ($item['size'] ?? '') === $where['size']) !== [])
            && (! isset($where['quantity']) || $quantity === $where['quantity'])
            && (! isset($where['phone']) || str_contains($phone, preg_replace('/\D/', '', $where['phone']) ?? ''));

        return $matches ? null : 'handed-over order does not match '.json_encode($where, JSON_UNESCAPED_UNICODE).': '.$summary;
    }

    /**
     * @param  array<string, mixed>  $check
     */
    private function latin(array $check, ChatEvalResult $result): ?string
    {
        foreach ($result->replies() as $reply) {
            $text = $reply;

            foreach ([...$check['allow'], ...$result->names] as $allowed) {
                $text = str_ireplace((string) $allowed, '', $text);
            }

            $text = preg_replace('~https?://\S+|\S+@\S+~u', '', $text) ?? $text;

            if (preg_match('~\b[A-Za-z]{3,}\b~u', $text, $word) === 1) {
                return "English word \"{$word[0]}\" in: ".$reply;
            }
        }

        return null;
    }
}
