<?php

namespace App\Services\Chat;

/**
 * Realistic buyer chats for trying the inbox without real ones: shown as "Try an example" and used by the demo seeder.
 * They mention products from the demo catalog.
 */
class SampleChats
{
    /**
     * @return list<array{key: string, label: string, channel: string, transcript: string}>
     */
    public static function all(): array
    {
        return [
            [
                'key' => 'order',
                'label' => 'Order with address',
                'channel' => 'whatsapp',
                'transcript' => <<<'TXT'
                    [22/11/2026, 10:14] მარიამ ლომიძე: გამარჯობა, შავი საღამოს კაბა M ზომაში ავიღებ
                    [22/11/2026, 10:15] ნინოს ბუტიკი: გამარჯობა მარიამ! კი, გვაქვს 😊
                    [22/11/2026, 10:16] მარიამ ლომიძე: ჩემი ნომერია 599 12 34 56
                    [22/11/2026, 10:16] მარიამ ლომიძე: მისამართი: თბილისი, პეკინის ქ. 24, ბ. 12
                    TXT,
            ],
            [
                'key' => 'size',
                'label' => 'Size question',
                'channel' => 'instagram',
                'transcript' => <<<'TXT'
                    nino.b_92: გამარჯობა, ოვერსაიზ ჰუდი რა ზომებია?
                    nino.b_92: 165 სმ ვარ და 55 კგ, რომელი მომერგება?
                    TXT,
            ],
            [
                'key' => 'price',
                'label' => 'Price and color',
                'channel' => 'facebook',
                'transcript' => <<<'TXT'
                    ანა გელაშვილი: რა ღირს ტყავის ჩანთა? ფასი მაინტერესებს
                    ანა გელაშვილი: ყავისფერი თუ გაქვთ?
                    TXT,
            ],
            [
                'key' => 'delivery',
                'label' => 'Delivery to a region',
                'channel' => 'facebook',
                'transcript' => <<<'TXT'
                    გიორგი კაპანაძე: ბათუმში თუ აგზავნით? კურიერით რამდენ ხანში მოვა?
                    TXT,
            ],
            [
                'key' => 'return',
                'label' => 'Exchange request',
                'channel' => 'instagram',
                'transcript' => <<<'TXT'
                    tamar.kavtaradze: გუშინ მივიღე კეტები 38 ზომა, მაგრამ პატარაა
                    tamar.kavtaradze: შეიძლება გადავცვალო 39-ზე?
                    TXT,
            ],
        ];
    }
}
