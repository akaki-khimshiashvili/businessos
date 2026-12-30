<?php

namespace App\Services\Leads;

use App\Enums\LeadSignal;
use App\Enums\ShopType;
use App\Services\Auth\PhoneNormalizer;

/**
 * What one message of an online shop's buyer shows about buying, by clear words in Georgian (also typed in Latin
 * letters), English and Russian. Free and instant; where the AI assistant answers, it adds what words alone miss.
 *
 * What the shop sells decides which words are about the product: a volume or shade for a cream, memory for a phone, the
 * number of guests for a cake, the width for a table.
 */
class SignalReader
{
    /** Words of someone looking for work or selling something: never a buyer. */
    private const NOT_A_BUYER = '/ვაკანსი|სამსახურ|დასაქმ|თანამშრომლობ|სარეკლამო|გთავაზობთ|vakansi|samsaxur|dasaqm|tanamshromlob|gtavazobt'
        .'|\b(job|jobs|vacancy|vacancies|hiring|cv|resume|collaborat\w*|partnership|seo|more followers)\b|ваканси|ищу работу|резюме|сотрудничеств/iu';

    /** About an order they already have, or a problem with it: nothing in the message says they want to buy. */
    private const ABOUT_AN_ORDER = '/დაბრუნებ|დამიბრუნ|დავაბრუნ|გადაცვლ|გადავცვალ|გამოცვალ|წუნდებ|დაზიანებ|გაფუჭ(?!დებ)|შევუკვეთე|ჩემი შეკვეთა|ჩემი ამანათ|არ (მომიტან|მოუტან|მოსულა|მისულა|ჩამოსულა)'
        .'|dabruneb|damibrun|davabrun|gadacvl|gadavcval|shevukvete|chemi shekveta|chemi amanat|\bar (momitan|mosula|misula|chamosula)'
        .'|\b(refund|return it|exchange it|damaged|broken|my order|i ordered)\b|возврат|вернуть|обменять|мой заказ|я заказал/iu';

    private const REFUSES = '/(აღარ|არ) (მინდა|მჭირდება)|გადავიფიქრე|სხვაგან (უკვე )?ვიყიდე|უკვე ვიყიდე|არ (ავიღებ|ვიყიდი|შევუკვეთავ)'
        .'|\b(aghar|agar|ar) (minda|mchirdeba)\b|gadavifiqre|gadavipikre|sxvagan (ukve )?viyide|ukve viyide|\bar (avigeb|viyidi|shevukvetav)\b'
        .'|\b(no longer want|don(\'|’)?t want|not interested|changed my mind|already (bought|got) (it|one)|never ?mind)\b|передумал|не (хочу|нужно|надо|беру)|уже купил|больше не интересует/iu';

    private const WANTS = '/მინდა|გვინდა|მჭირდება|გვჭირდება|მსურს|minda|gvinda|mchirdeba|gvchirdeba|msurs|\b(i|we)( (want|need)|( would|(\'|’)d) like)\b|хочу|хотим|хотел|нуж(ен|на|но|ны)(?!\p{L})/iu';

    private const WANTS_TO_ORDER = '/ავიღებ(?!დი)|ვიყიდი(?!დი)|ვყიდულობ|შევუკვეთ(?!ე)|შეკვეთა (მინდა|მსურს)|(მინდა|მსურს) (შეკვეთა|ყიდვა|შეძენა|შევიძინო|ვიყიდო|შევუკვეთო)|შეკვეთის (მიცემა|გაფორმება)|შემიკვეთ|(დამი|გამომი|მომი|დაგვი|გამოგვი|მოგვი)(მზად|ცხ)|(?<!რაც )(მომიტანეთ|მოგვიტანეთ|ჩამიწერ|ჩამიფუთ)|(?<!\p{L})(ვიღებ|ვიღებთ|ავიღოთ|შევუკვეთოთ)(?!\p{L})|ყიდვა მინდა|შეძენა მინდა|(როგორ|სად) (შევიძინო|შევიძენ|ვიყიდო)|გამომიგზავნ|დამიტოვე|გადამინახე|დამიჯავშნე|დაადასტურ|ვადასტურებ|გავაფორმოთ|ჩემი იქნება'
        .'|\b(w?avigeb(?!di)|viyidi|vyidulob|shevukvet(?!e\b)|sheukvet|shekveta minda|minda (shekveta|yidva|shedzena|shevidzino|viyido)|yidva minda|(rogor|sad) (shevidzino|shevidzen|viyido)|gamomigzavn|gamomigzavnet|damitove|gadaminaxe|gadaminakhe|daadastur|vadastureb|gavaformot|chemi iqneba|shemikvet|(dami|gamomi|momi)(mzad|cx|tskh)|(?<!rac )(momitanet|mogvitanet|chamiwer|chamitser)|vigeb|damijavshn)'
        .'|\b(i(\'|’)?ll take|i will take|i want to (buy|order)|i want (this|it)(?! to)|i(\'|’)?d like to (buy|order)|can i (buy|order|get|grab)|place an order|(put|set) \w+ aside|(reserve|save|hold) (it|one|this|them)|(yes,? )?i? ?confirm(ed)?|how (do|can) i order|send it to me)\b'
        .'|хочу (купить|заказать)|оформ(ите|ить) заказ|как заказать|(?<!\p{L})(возьму|беру)(?!\p{L})|заказываю|подтверждаю|(отложите|оставьте|привезите) (мне|нам|его|её|ее)|(?<!\p{L})да,? давайте/iu';

    /** "Send me a photo" is not "send me the dress". */
    private const ASKS_FOR_PHOTO = '/ფოტო|სურათ|ვიდეო|ლინკ|foto|surat|video|link|photo|picture|фото|видео/iu';

    private const ASKS_PAYMENT = '/გადავიხად|(თანხ|ფულ)[^.?!]{0,25}(გადმოვიტან|მივცე|გავაგზავნ|გადმოგიგზავნ)|(ფულს|თანხას) (სად|როგორ)|გადახდ|გადავიხდ|ანგარიშ|რეკვიზიტ|ჩავრიცხ|ჩაგირიცხ|გადარიცხვ|გადავრიცხ|გადმოვრიცხ|გადმოგირიცხ|ბარათით|ნაღდ'
        .'|gadavixad|gadavikhad|gadaxd|gadakhd|angarish|rekvizit|chavricx|gadaricxv|chagiricx|gadavricx|gadmovricx|\bbaratit|\bnaghd|\bnagd'
        .'|\b(how (do|can|should) (i|we) pay|send (you )?the money|transfer the money|pay (in )?cash|payment|pay by|bank details|account number|iban)\b|как оплатить|картой|оплат|реквизит|куда .{0,12}перевести/iu';

    private const ASKS_INSTALMENTS = '/განვადებ|განაწილებ|ნაწილ-ნაწილ|თვეში რამდენ|ganvadeb|gana(w|ts|c)ileb|nawil-nawil|tveshi ramden|\b(instal?lments?|monthly payments?|on credit)\b|рассрочк|в кредит/iu';

    /** "2 pieces", "3 კილო": with a wish it is an order. */
    private const AMOUNT = '/(\d+|ერთი|ორი|სამი|ოთხი|ხუთი|ათი|\b(erti|ori|sami|otxi|xuti|ati|one|two|three))[ -]?(ცალ|ნაჭერ|კილო|კგ|კოლოფ|ყუთ|შეკვრ|cal|tsal|kilo|kg|kolof|pieces?|pcs|box|шт|кг|кило|короб)/iu';

    private const DEADLINE = '/(?<!\p{L})(დღეს|ხვალ|ზეგ|ორშაბათ|სამშაბათ|ოთხშაბათ|ხუთშაბათ|პარასკევ|შაბათ|კვირას|კვირისთვის)|დაბადების დღ|სასწრაფ|ქორწილ|იუბილე|ნათლობ'
        .'|\d (იანვ|თებერ|მარტ|აპრილ|მაის|ივნის|ივლის|აგვისტ|სექტემბ|ოქტომბ|ნოემბ|დეკემბ)'
        .'|\b(dges|dghes|xval|khval|zeg|orshabat|samshabat|otxshabat|xutshabat|paraskev|shabat)|dabadebis dg|saswraf|sastsraf|qorwil|iubile|natloba'
        .'|\b(today|tomorrow|by (monday|tuesday|wednesday|thursday|friday|saturday|sunday|the weekend)|urgent|birthday|wedding)\b|сегодня|завтра|срочно|(?<!\p{L})(понедельник|вторник|сред[уы]|четверг|пятниц|суббот|воскресень)|день рождения|свадьб/iu';

    /** "Are you open today?" needs no date for the goods. */
    private const OPENING_HOURS = '/ღია ხართ|მუშაობ|ghia xart|gia xart|mushaob|\bopen\b|работаете|открыт/iu';

    private const DELIVERY = '/მიტან|მოტან|მოგაქვთ|მომიტან|ჩამოიტან|მოიტან|მიწოდებ|კურიერ|გზავნით|აგზავნ|გაგზავნ|როდის მო(ვა|მივა)|რეგიონ'
        .'|mitan|motan|mogaqvt|momitan|moitan|chamoitan|mitsodeb|miwodeb|kurier|gzavnit|agzavn|gagzavn|rodis mo(va|miva)|\bregion|\b(deliver|delivery|shipping|ship to|courier)\b|доставк|привез/iu';

    private const SIZE = '/ზომ|მომერგ|მერგებ|\d ?-? ?(კილო|ლიტრ|სანტიმეტრ)?იანი|\d ?-?iani\b|\bzom|momerg|mergeb|\b(sizes?|will it fit|in (an? )?(small|medium|large))\b|размер'
        .'|(?<![\p{L}\p{N}\'’])(xs|xl|xxl|xxxl|[sml])(?![\p{L}\p{N}\'’])|(?<!\d)(3[4-9]|4[0-7])[ -]?(იანი|iani|ზომა|zoma)/iu';

    /** Which one of the product: its volume, memory, weight or dimensions, by what the shop sells. Clothing needs only SIZE; for shoes a number alone ("40?") is one too. */
    private const WHICH_ONE = [
        'shoes' => '^[\s\p{P}]*(3[4-9]|4[0-7])[\s\p{P}]*$',
        'cosmetics' => '(\d|რამდენი|ramdeni|сколько|how many) ?(მლ|ml|мл)(?!\p{L})|მოცულობ|(?<!\p{L})ტონ|ელფერ|moculob|motsulob|\bton(i|eb|al)|elfer|\b(volume|shades?)\b|объ[её]м|оттен',
        'jewelry' => 'სიგრძ|sigrdz|\b(length|how long is)\b|длин',
        'electronics' => '(\d|რამდენი|ramdeni|сколько|how many) ?(გბ|ტბ|gb|tb|гб|тб)(?!\p{L})|(?<!\d)(64|128|256|512)(?!\d)|მეხსიერებ|მოდელ|დიუმ|mexsiereb|mekhsiereb|model|diumi|\b(storage|memory|inch(es)?)\b|память|модел|дюйм',
        'food' => '(\d|რამდენი|ramdeni|сколько|how many) ?(კგ|გრ|გრამ\p{L}*|kg|gr?|grami?|кг|гр?|грамм\p{L}*)(?!\p{L})|კილო|(?<!\p{L})წონ|კაცზე|კაციან|რამდენ კაც|პორცი|kilo|\b(wona|tsona)|kacze|katsze|kacian|porci|\b(weight|portions?|people|guests|servings)\b|(?<!\p{L})(вес|кило|порци|человек)',
        'home' => '(\d|რამდენი|ramdeni|сколько|how many) ?(სმ|მმ|სანტიმეტრ\p{L}*|cm|mm|santimetr\p{L}*|см|мм)(?!\p{L})|\d ?[x×хX*] ?\d|სიგრძ|სიგან|სიმაღლ|გაბარიტ|sigrdz|sigan|simagh?l|gabarit|\b(dimensions?|width|height|length|how (wide|tall|long|big))\b|ширин|высот|длин|габарит',
    ];

    /** About the product, whatever the shop sells. */
    private const DETAILS = 'ორიგინალ|ნამდვილი|ყალბ|ხარისხ|მასალ|რისგან|ფერებ|რა ფერ|აღწერა|originali|namdvili|\byalbi|xarisx|khariskh|masal|risgan|\bfereb|\bra fer|\b(original|authentic|genuine|quality|material|colou?rs?)\b|оригинал|качеств|материал|цвета'
        .'|შეკვეთით (ა?მზად|აკეთ)|დაამზადებ|daamzadeb|\bcustom|на заказ';

    /** What else buyers of such a shop ask about the product before they decide. */
    private const DETAILS_OF = [
        'cosmetics' => 'შემადგენლობ|ინგრედიენტ|ვარგისიანობ|ვადა (აქვს|როდ)|კანის(თვის)?|თმის(თვის)?|ცხიმიან|მგრძნობიარ|ალერგ|ტესტერ|სურნელ|(?<!\p{L})სუნი|shemadgenlob|ingredient|vargisian|\bkanis|\btmis|cximian|mshral|alerg|tester|surnel|\b(skin|hair|sample|scent|smell|expir\w+)\b|состав|срок годности|кож|волос|аромат|пробник',
        'jewelry' => 'სინჯ|ოქრო|ვერცხლ|გაშავ|გრავირ|ყუთ|საჩუქ|გაუნათ|sinji|\boqro|vercxl|vertskhl|gashav|gravir|\byut|sachuq|\b(gold|silver|carat|karat|tarnish|engrav\w*|gift|box)\b|проб[аы]|золот|серебр|гравиров|чернеет|подароч',
        'electronics' => 'გარანტი|მახასიათებ|ბატარე|ელემენტ|თავსებად|უხდებ|უერთდებ|მეორად|დალუქ|(?<!\p{L})ახალია|garanti|maxasiateb|batare|tavsebad|uxdeba|uertdeba|meorad|daluq|\baxalia|\b(warranty|guarantee|specs|battery|compatible|used|brand new|sealed|work with)\b|гаранти|характеристик|батаре|подойд[её]т|подходит|б\/у|новый',
        'food' => '(?<!\p{L})ახალი|ინგრედიენტ|შემადგენლობ|ალერგ|თხილ|გლუტენ|შაქრ|სამარხვ|ვეგან|(?<!\p{L})გემო|შიგთავს|ინახებ|შეინახ|გაფუჭდებ|წარწერ|დიზაინ|\baxali|ingredient|txil|gluten|shaqr|samarxv|\bgemo|shigtavs|inaxeb|gafuchdeb|warwer|dizain|\b(fresh|nuts|sugar|vegan|flavou?rs?|filling|keep|inscription|design)\b|свеж|состав|орех|сахар|вкус|начинк|хранит|надпис',
        'home' => 'აწყობ|აიწყობ|სართულ|ლიფტ|(?<!\p{L})ხის(გან)?(?!\p{L})|მდფ|ირეცხ|გარანტი|awyob|atsyob|sartul|\bxis\b|\bmdf\b|irecx|garanti|\b(assembl\w+|floor|wood(en)?|washable|warranty)\b|сборк|собира|этаж|лифт|дерев|стира|гаранти',
        'other' => 'ასაკ|asakis|\bages?\b|возраст',
    ];

    /** A repair, or something they want to sell to the shop: nothing to buy. Not for a home shop, where "I am renovating" is a buyer. */
    private const REPAIR_OR_SELLS = '/შეკეთ|შეაკეთ|რემონტ|(?<!ვ)ყიდულობთ|იბარებთ|სანაცვლოდ|sheketeb|sheaketeb|\baketebt telefon|telefons? aketebt|\bremont|\byidulobt|ibarebt|sanacvlod|\b(repairs?|fix my|trade.?in|do you buy)\b|ремонт|почин|скупа/iu';

    private const PRICE = '/(?<!ძვირ)ფას|ღირს|ღირებ|რა ჯდება|(დამი|და)?ჯდება|რამდენად (იყიდება|ყიდით)|ramdenad (iyideba|yidit)|^[\s\p{P}]*(რამდენი|ramdeni)[\s\p{P}]*$|რამდენია|რამდენი ლარ|რა თანხა|\bfas(i|ebi|ad|dak)|\bpasi\b|\bgh?irs|\be?gh?ireb|ra jdeba|(dami|da)jdeba|ramdenia|ramdeni lar|ra tanxa'
        .'|\b(prices?|how much|cost|discount)\b|цен[аыу]|сколько (стоит|за|будет)|поч[её]м|скидк/iu';

    /** "Do you have…", "is it in stock?": about a product, even when no words say which. */
    private const AVAILABILITY = '/გაქვთ|\d არის\?|მარაგ|დარჩ(ა|ენილი)|\b(gaqvt|gakvt|marag|darcha)|\d aris\?|\b(in stock|available|do you have)\b|в наличии|есть ли/iu';

    private const EXPENSIVE = '/ძვირ(?!ფას)|dzvir(?!fas|pas)|zviria|\b(expensive|too much|pricey)\b|дорог(о|ая|ой)|дороговат/iu';

    private const LOOKING = '/ვათვალიერებ|უბრალოდ (ვიკითხე|მაინტერეს|ვკითხულობ)|ისე ვიკითხე|vatvaliereb|ubralod (vikitxe|vikitkhe|mainteres)|ise vikit'
        .'|\b(just looking|just asking|just browsing|just curious)\b|просто (смотрю|спросил|интересуюсь)/iu';

    private const THINKING = '/ვიფიქრებ|დავფიქრდები|მოვიფიქრებ|მერე მოგწერ|შემოგეხმიან|vifiqreb|vipikreb|davfiqrdeb|davpikrdeb|movifiqreb|movipikreb|mere mogwer|mere mogtser|shemogexmian'
        .'|\b(i(\'|’)?ll think|let me think|think about it|maybe later)\b|подумаю|может позже/iu';

    /** A message that only closes the talk: nobody has to answer it. */
    private const CLOSING = '/^[\s\p{P}\p{S}\p{M}\x{200D}\x{FE0F}]*((დიდი |ძალიან |დიდი დიდი )?(მადლობა|გმადლობთ|მადლობ)|კარგი|კაი|ოკ(ეი)?|გასაგებია|ნახვამდის|კარგად|(didi |dzalian )?(madloba|gmadlobt)|kargi|kai|ok(ay|ei)?|gasagebia|naxvamdis|thanks?( you)?( so much)?|great|bye|спасибо|хорошо|ок|понятно)?[\s\p{P}\p{S}\p{M}\x{200D}\x{FE0F}]*$/iu';

    /**
     * @param  ShopType  ...$kinds  Everything the shop sells
     * @return list<LeadSignal>
     */
    public function read(string $text, ShopType ...$kinds): array
    {
        if (trim($text) === '') {
            return [];
        }

        if (preg_match(self::NOT_A_BUYER, $text) === 1) {
            return [LeadSignal::NotABuyer];
        }

        if (preg_match(self::ABOUT_AN_ORDER, $text) === 1 || (! in_array(ShopType::Home, $kinds, true) && preg_match(self::REPAIR_OR_SELLS, $text) === 1)) {
            return [];
        }

        $is = fn (string $pattern, string $in): bool => preg_match($pattern, $in) === 1;
        // "I don't want the red one, I want the black one" is no refusal; what is refused is not read as wanted either.
        $rest = (string) preg_replace(self::REFUSES, ' ', $text);
        $refuses = $rest !== $text && ! $is(self::WANTS, $rest) && ! $is(self::WANTS_TO_ORDER, $rest);

        if ($refuses) {
            return $is(self::EXPENSIVE, $rest) ? [LeadSignal::Refuses, LeadSignal::TooExpensive] : [LeadSignal::Refuses];
        }

        $delivery = $is(self::DELIVERY, $rest);
        $expensive = $is(self::EXPENSIVE, $rest);
        $deadline = $is(self::DEADLINE, $rest) && ! $is(self::OPENING_HOURS, $rest);
        // "I want 2 kilos"; and food wanted for a day is an order, where a dress for Friday may still be one of many.
        $wants = $is(self::WANTS_TO_ORDER, $rest) || ($is(self::WANTS, $rest) && ($is(self::AMOUNT, $rest) || ($deadline && in_array(ShopType::Food, $kinds, true))));

        $found = [
            [LeadSignal::WantsToOrder, $wants && ! $is(self::ASKS_FOR_PHOTO, $rest)],
            [LeadSignal::AsksPayment, $is(self::ASKS_PAYMENT, $rest)],
            [LeadSignal::AsksInstalments, $is(self::ASKS_INSTALMENTS, $rest)],
            [LeadSignal::GavePhone, $this->hasPhoneNumber($rest)],
            [LeadSignal::HasDeadline, $deadline],
            [LeadSignal::NamedProduct, $is(self::AVAILABILITY, $rest)],
            [LeadSignal::AsksDelivery, $delivery],
            [LeadSignal::AsksSize, $is(self::SIZE, $rest) || $this->asks(self::WHICH_ONE, $kinds, $rest)],
            [LeadSignal::AsksDetails, $is('/'.self::DETAILS.'/iu', $rest) || $this->asks(self::DETAILS_OF, $kinds, $rest)],
            [LeadSignal::AsksPrice, $is(self::PRICE, $rest)],
            [LeadSignal::DeliveryTooExpensive, $expensive && $delivery],
            [LeadSignal::TooExpensive, $expensive && ! $delivery],
            [LeadSignal::JustLooking, $is(self::LOOKING, $rest)],
            [LeadSignal::WillThink, $is(self::THINKING, $rest)],
        ];

        return array_values(array_map(fn (array $signal): LeadSignal => $signal[0], array_filter($found, fn (array $signal): bool => $signal[1])));
    }

    /**
     * Not about buying at all: a job, an offer, an order they already have, a repair.
     */
    public function isAboutSomethingElse(string $text, ShopType ...$kinds): bool
    {
        return preg_match(self::NOT_A_BUYER, $text) === 1 || preg_match(self::ABOUT_AN_ORDER, $text) === 1
            || (! in_array(ShopType::Home, $kinds, true) && preg_match(self::REPAIR_OR_SELLS, $text) === 1);
    }

    /**
     * Whether the words of these kinds of goods are in the message. A shop that sells something else may sell any of it.
     *
     * @param  array<string, string>  $words
     * @param  array<ShopType>  $kinds
     */
    private function asks(array $words, array $kinds, string $text): bool
    {
        $patterns = in_array(ShopType::Other, $kinds, true) ? $words : array_intersect_key($words, array_flip(array_map(fn (ShopType $kind): string => $kind->value, $kinds)));

        return array_any($patterns, fn (string $pattern): bool => preg_match('/'.$pattern.'/iu', $text) === 1);
    }

    /**
     * "Thanks", "ok", a heart: nobody has to answer it.
     */
    public function isClosing(string $text): bool
    {
        return trim($text) !== '' && preg_match(self::CLOSING, $text) === 1 && ! str_contains($text, '?');
    }

    public function hasPhoneNumber(string $text): bool
    {
        preg_match_all('/(?<![\d])\+?\d[\d\s\-().]{7,18}\d(?!\d)/u', $text, $matches);

        return array_any($matches[0], fn (string $candidate): bool => PhoneNormalizer::normalizeMobile($candidate) !== null);
    }
}
