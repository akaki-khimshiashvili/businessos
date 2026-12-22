<?php

namespace App\Services\Assistant;

/**
 * What a reply is checked against (see ReplyGuard): the calendar, the facts the model was given and what the app really
 * did this turn.
 */
final readonly class ReplyFacts
{
    /**
     * @param  string  $today  Today in the business's time zone (Y-m-d)
     * @param  string  $language  The language the buyer is answered in: ka, en or ru
     * @param  string  $known  Everything the model was told and everything said in the chat: any time, price or length in a reply must be found here
     * @param  bool  $strict  A booking business (times, prices, lengths, claims and invented offers are checked too); false for a shop or a responder
     * @param  bool  $booked  A visit was really saved this turn
     * @param  bool  $changed  A visit was really cancelled or moved this turn (or was cancelled a moment ago)
     * @param  bool  $handingOver  The chat goes to the team with this reply
     * @param  list<string>  $names  Names of services, specialists and people: they are no part of the language check
     * @param  list<string>  $times  Further times the reply may name (the ones offered this turn)
     * @param  list<string>  $visitTimes  The times of the visits already booked from this chat
     */
    public function __construct(
        public string $today,
        public string $language,
        public string $known,
        public bool $strict = true,
        public bool $booked = false,
        public bool $changed = false,
        public bool $handingOver = false,
        public array $names = [],
        public array $times = [],
        public array $visitTimes = [],
    ) {}
}
