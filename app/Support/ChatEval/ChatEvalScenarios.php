<?php

namespace App\Support\ChatEval;

use Closure;

/**
 * The saved scenarios: every tests/Eval/scenarios/*.php returns a list of them. A scenario is
 * {id, business, language, turns, expect, setup?}; see Expect for the checks.
 *
 * @phpstan-type Scenario array{id: string, business: string, language: string, turns: list<string>, expect: list<mixed>, setup?: Closure}
 */
final class ChatEvalScenarios
{
    public const LANGUAGES = ['ka', 'latin-ka', 'en', 'ru'];

    public static function directory(): string
    {
        return base_path('tests/Eval/scenarios');
    }

    /**
     * Every scenario of every file, in file then list order.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        $all = [];
        $files = glob(self::directory().'/*.php') ?: [];
        sort($files);

        foreach ($files as $file) {
            foreach ((array) require $file as $scenario) {
                $all[] = [...$scenario, 'file' => basename($file)];
            }
        }

        return $all;
    }

    /**
     * What is wrong with a scenario (empty when it is well-formed).
     *
     * @param  array<string, mixed>  $scenario
     * @return list<string>
     */
    public static function problems(array $scenario): array
    {
        $problems = [];
        $id = is_string($scenario['id'] ?? null) && $scenario['id'] !== '' ? $scenario['id'] : '(no id)';

        if ($id === '(no id)') {
            $problems[] = 'missing id';
        }

        if (! in_array($scenario['business'] ?? null, ChatEvalFixtures::businesses(), true)) {
            $problems[] = "{$id}: unknown business ".json_encode($scenario['business'] ?? null);
        }

        if (! in_array($scenario['language'] ?? null, self::LANGUAGES, true)) {
            $problems[] = "{$id}: language must be one of ".implode(', ', self::LANGUAGES);
        }

        $turns = $scenario['turns'] ?? null;

        if (! is_array($turns) || $turns === [] || array_filter($turns, fn (mixed $turn): bool => ! is_string($turn) || trim($turn) === '') !== []) {
            $problems[] = "{$id}: turns must be a non-empty list of non-empty strings";
        }

        $expect = $scenario['expect'] ?? null;

        if (! is_array($expect) || $expect === []) {
            $problems[] = "{$id}: needs at least one expectation";
        } else {
            $checker = new ChatEvalChecker;

            foreach ($expect as $index => $check) {
                if (($problem = $checker->problem($check)) !== null) {
                    $problems[] = "{$id}: expectation #{$index}: {$problem}";
                }
            }
        }

        if (isset($scenario['setup']) && ! $scenario['setup'] instanceof Closure) {
            $problems[] = "{$id}: setup must be a closure";
        }

        return $problems;
    }

    /**
     * Whether a --kind filter (clinic, shop, responder, appointments, or a kind like auto) covers the scenario.
     *
     * @param  array<string, mixed>  $scenario
     */
    public static function inKind(array $scenario, string $kind): bool
    {
        $business = (string) $scenario['business'];

        return in_array($kind, [$business, strtok($business, ':'), substr((string) strstr($business, ':'), 1)], true);
    }
}
