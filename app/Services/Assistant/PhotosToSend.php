<?php

namespace App\Services\Assistant;

use App\Models\ChatConversation;
use App\Models\Product;
use App\Models\ProductPhoto;

/**
 * Which photos go to the buyer after a reply. A product's main photo the first time; when the buyer asks for more, the
 * next ones that have not gone out in this chat yet. Each photo sent is remembered on its message ("sentPhotos").
 */
class PhotosToSend
{
    /** Most photos sent after one reply. */
    public const MAX = 3;

    /**
     * @return list<array{product: Product, photo: ProductPhoto|null}> A null photo is the product's main one
     */
    public static function for(AssistantDecision $decision, ChatConversation $conversation): array
    {
        $products = Product::query()->whereIn('id', $decision->photos)->whereNotNull('image_path')->with('photos')->get()->keyBy('id');
        $sent = self::sent($conversation->currentMessages());
        $chosen = [];

        foreach ($decision->photos as $productId) {
            $product = $products->get($productId);

            if ($product === null) {
                continue;
            }

            if (! $decision->morePhotos) {
                $chosen[] = ['product' => $product, 'photo' => null];

                continue;
            }

            foreach ([null, ...$product->photos->all()] as $photo) {
                if (! in_array(self::key($product->id, $photo?->id), $sent, true)) {
                    $chosen[] = ['product' => $product, 'photo' => $photo];
                }
            }
        }

        return array_slice($chosen, 0, self::MAX);
    }

    /**
     * What a message that carried photos remembers about them.
     *
     * @param  list<array{product: Product, photo: ProductPhoto|null}>  $photos
     * @return list<string>
     */
    public static function remembered(array $photos): array
    {
        return array_map(fn (array $one): string => self::key($one['product']->id, $one['photo']?->id), $photos);
    }

    /**
     * The photos the assistant sent in these messages, in order and once each, as "product:photo" (photo 0: the main one).
     *
     * @param  array<array-key, array<string, mixed>>  $messages
     * @return list<string>
     */
    public static function sent(array $messages): array
    {
        return collect($messages)->flatMap(fn (array $message): array => self::sentIn($message))->unique()->values()->all();
    }

    /**
     * @param  array<string, mixed>  $message
     * @return list<string>
     */
    public static function sentIn(array $message): array
    {
        if (is_array($message['sentPhotos'] ?? null)) {
            return array_values($message['sentPhotos']);
        }

        // Sent before the photos were remembered: it was always the main one.
        return ($message['byAssistant'] ?? false) === true && ($message['attachment'] ?? null) === 'image'
            ? array_map(fn (int $productId): string => self::key($productId, null), array_values($message['productIds'] ?? []))
            : [];
    }

    private static function key(int $productId, ?int $photoId): string
    {
        return $productId.':'.($photoId ?? 0);
    }
}
