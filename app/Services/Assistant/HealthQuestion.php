<?php

namespace App\Services\Assistant;

/**
 * Whether a message asks for health advice: it names a pain, an allergy, an injury, a condition or a medicine AND asks
 * what is good, safe or better for it. The assistant never answers these: the team does. A plain booking that only
 * mentions a complaint ("my back hurts, I want a massage") is not one.
 */
final class HealthQuestion
{
    private const HEALTH = '/მტკივა|ტკივილ|ალერგი|ტრავმ|დაზიან|ორსულ|(?<!\p{L})ავად|დაავადებ|წნევ|დიაბეტ|სისხლდენ|ჭრილობ|ანთებ|შეშუპ|გაღიზიანებ|ინფექცი|მედიკამენტ|წამალ|ოპერაცი|ქირურგ|mtkiva|tkivil|alergi|ortsul|orsul|(?<!\p{L})avad|diabet|wamal|operaci|болит|боль(?!ш)|аллерг|беремен|травм|воспален|давлен|диабет|лекарств|операци|ожог|pain(?!t)|hurts|allerg|pregnan|injur|surgery|diabet|medic|infect|(?<!\p{L})rash|asthma/iu';

    private const ADVICE = '/\?|რომელი|რომელია|უკეთეს|კარგია|კარგი არის|მოდგება|შეიძლება|საშიშ|უსაფრთხო|ეხმარება|გამოდგება|რჩევა|რეკომენდ|romeli|uketes|kargia|sheidzleba|safrtxo|rcheva|какой|какая|какое|лучше|можно|безопасн|подойд|поможет|стоит|посоветуй|which|better|safe|good for|can i|should|recommend|advice|help/iu';

    public static function asksForAdvice(string $text): bool
    {
        return preg_match(self::HEALTH, $text) === 1 && preg_match(self::ADVICE, $text) === 1;
    }
}
