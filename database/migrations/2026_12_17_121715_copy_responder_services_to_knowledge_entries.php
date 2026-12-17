<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** KnowledgeEntry::MAX_TITLE_CHARS when this migration was written. */
    private const MAX_TITLE_CHARS = 120;

    /**
     * An AI responder has no services page any more: what it wrote about each service becomes a knowledge entry, which
     * is what its assistant reads. The services rows stay. Running it again adds nothing.
     */
    public function up(): void
    {
        $shops = DB::table('shops')->where('business_type', 'responder')->get(['id', 'currency']);

        foreach ($shops as $shop) {
            $entries = DB::table('knowledge_entries')->where('shop_id', $shop->id)->orderBy('id')->get(['title', 'body'])
                ->map(fn (object $entry): array => ['title' => mb_strtolower(trim($entry->title)), 'body' => $entry->body])
                ->all();

            foreach (DB::table('services')->where('shop_id', $shop->id)->orderBy('id')->get() as $service) {
                $name = trim($service->name);
                $text = trim((string) $service->description) !== '' ? trim($service->description) : $name;

                if ($service->price !== null) {
                    $amount = rtrim(rtrim(number_format($service->price / 100, 2, '.', ''), '0'), '.');
                    $text .= "\nPrice: ".($service->price_from ? 'from ' : '').$amount.' '.$shop->currency;
                }

                $title = mb_substr($name, 0, self::MAX_TITLE_CHARS);

                if (array_any($entries, fn (array $entry): bool => $this->isSameTitle($entry['title'], $title) && str_contains($entry['body'], $text))) {
                    continue;
                }

                $taken = array_column($entries, 'title');

                for ($number = 2; in_array(mb_strtolower($title), $taken, true); $number++) {
                    $suffix = " ({$number})";
                    $title = mb_substr($name, 0, self::MAX_TITLE_CHARS - mb_strlen($suffix)).$suffix;
                }

                DB::table('knowledge_entries')->insert([
                    'shop_id' => $shop->id,
                    'title' => $title,
                    'body' => $text,
                    'is_active' => (bool) $service->is_active,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $entries[] = ['title' => mb_strtolower($title), 'body' => $text];
            }
        }
    }

    public function down(): void {}

    /**
     * The title itself, or the numbered copy an earlier run made of it.
     */
    private function isSameTitle(string $existing, string $title): bool
    {
        $title = mb_strtolower($title);

        return $existing === $title || preg_match('/^'.preg_quote($title, '/').' \(\d+\)$/u', $existing) === 1;
    }
};
