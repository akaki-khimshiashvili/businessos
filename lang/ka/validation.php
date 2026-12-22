<?php

/*
|--------------------------------------------------------------------------
| Georgian validation messages
|--------------------------------------------------------------------------
| Rules not listed here fall back to English (APP_FALLBACK_LOCALE=en).
*/

return [
    'accepted' => 'საჭიროა :attribute-ის დადასტურება.',
    'array' => ':attribute უნდა იყოს სია.',
    'boolean' => ':attribute უნდა იყოს „კი“ ან „არა“.',
    'confirmed' => ':attribute არ ემთხვევა.',
    'current_password' => 'პაროლი არასწორია.',
    'date' => ':attribute არ არის სწორი თარიღი.',
    'digits' => ':attribute უნდა შედგებოდეს :digits ციფრისგან.',
    'email' => 'შეიყვანეთ სწორი ელფოსტა.',
    'enum' => 'არჩეული :attribute არასწორია.',
    'exists' => 'არჩეული :attribute არ მოიძებნა.',
    'file' => ':attribute უნდა იყოს ფაილი.',
    'image' => ':attribute უნდა იყოს სურათი.',
    'in' => 'არჩეული :attribute არასწორია.',
    'integer' => ':attribute უნდა იყოს მთელი რიცხვი.',
    'max' => [
        'array' => ':attribute არ უნდა შეიცავდეს :max ელემენტზე მეტს.',
        'file' => ':attribute არ უნდა აღემატებოდეს :max კილობაიტს.',
        'numeric' => ':attribute არ უნდა აღემატებოდეს :max-ს.',
        'string' => ':attribute არ უნდა აღემატებოდეს :max სიმბოლოს.',
    ],
    'min' => [
        'array' => ':attribute უნდა შეიცავდეს მინიმუმ :min ელემენტს.',
        'file' => ':attribute უნდა იყოს მინიმუმ :min კილობაიტი.',
        'numeric' => ':attribute უნდა იყოს მინიმუმ :min.',
        'string' => ':attribute უნდა შეიცავდეს მინიმუმ :min სიმბოლოს.',
    ],
    'numeric' => ':attribute უნდა იყოს რიცხვი.',
    'password' => [
        'letters' => ':attribute უნდა შეიცავდეს მინიმუმ ერთ ასოს.',
        'mixed' => ':attribute უნდა შეიცავდეს დიდ და პატარა ასოებს.',
        'numbers' => ':attribute უნდა შეიცავდეს მინიმუმ ერთ ციფრს.',
        'symbols' => ':attribute უნდა შეიცავდეს მინიმუმ ერთ სიმბოლოს.',
        'uncompromised' => 'ეს პაროლი მონაცემთა გაჟონვაში გამოჩნდა. აირჩიეთ სხვა.',
    ],
    'date_format' => ':attribute არ არის სწორი ფორმატით.',
    'not_regex' => ':attribute არასწორია.',
    'regex' => ':attribute არასწორია.',
    'prohibited' => 'ეს ველი უნდა დარჩეს ცარიელი.',
    'required' => 'შეავსეთ :attribute.',
    'required_if' => 'შეავსეთ :attribute.',
    'string' => ':attribute უნდა იყოს ტექსტი.',
    'unique' => 'ასეთი :attribute უკვე გამოყენებულია.',
    'url' => ':attribute უნდა იყოს სწორი ბმული.',

    'attributes' => [
        'name' => 'სახელი',
        'shop_name' => 'მაღაზიის სახელი',
        'email' => 'ელფოსტა',
        'phone' => 'ტელეფონი',
        'password' => 'პაროლი',
        'identifier' => 'ელფოსტა ან ტელეფონი',
        'code' => 'კოდი',
        'city' => 'ქალაქი',
        'address' => 'მისამართი',
        'channel' => 'არხი',
        'locale' => 'ენა',
        'theme' => 'იერსახე',
        'sku' => 'არტიკული',
        'sell_price' => 'გასაყიდი ფასი',
        'cost_price' => 'თვითღირებულება',
        'image' => 'ფოტო',
        'variants' => 'ვარიანტები',
        'variants.*.size' => 'ზომა',
        'variants.*.color' => 'ფერი',
        'variants.*.stock_qty' => 'მარაგი',
        'file' => 'ფაილი',
        'instagram_handle' => 'Instagram',
        'facebook_id' => 'Facebook',
        'notes' => 'შენიშვნები',
    ],
];
