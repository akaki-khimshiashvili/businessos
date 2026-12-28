<?php

namespace App\Http\Controllers;

use App\Enums\CustomerStage;
use App\Enums\LeadLevel;
use App\Enums\LeadSignal;
use App\Enums\OrderChannel;
use App\Enums\ShopType;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Lead;
use App\Services\Auth\PhoneNormalizer;
use App\Services\Leads\OrderRhythm;
use App\Support\Tenancy\CurrentShop;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Leads": who is most likely to order from an online shop, most likely first. Three lists that never share a person:
 * people who have not bought yet, past buyers (writing again, or due to order again), and those who were interested and
 * went quiet.
 */
class LeadListController extends Controller
{
    public const LISTS = ['new', 'returning', 'quiet'];

    private const LEVELS = ['hot', 'warm', 'cold'];

    private const PER_PAGE = 24;

    public function __construct(private OrderRhythm $rhythm, private CurrentShop $currentShop) {}

    public function __invoke(Request $request): Response
    {
        // It lists buyers by name and phone.
        Gate::authorize('viewAny', Customer::class);

        $list = in_array($request->string('list')->toString(), self::LISTS, true) ? $request->string('list')->toString() : 'new';
        $level = in_array($request->string('level')->toString(), self::LEVELS, true) ? LeadLevel::from($request->string('level')->toString()) : null;
        $seesChats = $request->user()?->can('viewAny', ChatConversation::class) ?? false;

        $people = $this->people($list)
            ->when($level !== null, fn (Builder $query) => $query->where('leads.level', $level))
            ->select('customers.*')
            ->addSelect(['leads.id as lead_id', 'due.gap as due_gap'])
            ->addSelect(['chat_id' => ChatConversation::query()->withWords()->select('id')->whereColumn('customer_id', 'customers.id')->orderByRaw('last_message_at desc nulls last')->limit(1)])
            // The most likely first; then whoever has waited longest for an answer, then whoever wrote last.
            ->orderByRaw('leads.score desc nulls last, leads.waiting_since asc nulls last, leads.last_buyer_at desc nulls last')
            ->orderBy('customers.id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $leads = Lead::query()->whereKey($people->getCollection()->pluck('lead_id')->filter()->all())->get()->keyBy('id');

        return Inertia::render('Customers/Leads', [
            'list' => $list,
            'level' => $level?->value,
            'counts' => collect(self::LISTS)->mapWithKeys(fn (string $name): array => [$name => $this->people($name)->count()])->all(),
            'levelCounts' => [
                ...array_fill_keys(self::LEVELS, 0),
                ...$this->people($list)->whereNotNull('leads.level')->toBase()->selectRaw('leads.level, count(*) as total')->groupBy('leads.level')->pluck('total', 'level')->all(),
            ],
            'total' => $people->total(),
            'leads' => Inertia::scroll($people->through(fn (Customer $customer): array => $this->row($customer, $leads->get($customer->getAttribute('lead_id')), $seesChats))),
        ]);
    }

    /**
     * @return Builder<Customer>
     */
    private function people(string $list): Builder
    {
        $quiet = Lead::query()->quiet($this->type())->select('id');

        return Customer::query()
            ->whereNull('customers.blacklisted_at')
            ->leftJoin('leads', fn (JoinClause $join) => $join->on('leads.customer_id', '=', 'customers.id')
                ->where('leads.is_current', true)
                ->whereNull('leads.ordered_at')
                ->where('leads.last_buyer_at', '>=', now()->subDays((int) config('businessos.leads.list_days'))))
            ->leftJoinSub($this->rhythm->due(), 'due', 'due.customer_id', '=', 'customers.id')
            // The team said they are not a lead.
            ->where(fn (Builder $query) => $query->whereNull('leads.level')->orWhere('leads.level', '!=', LeadLevel::None))
            ->when($list === 'new', fn (Builder $query) => $query->where('customers.stage', CustomerStage::Lead)->whereNotNull('leads.id')->whereNotIn('leads.id', $quiet))
            ->when($list === 'returning', fn (Builder $query) => $query->where('customers.stage', CustomerStage::Customer)
                ->where(fn (Builder $either) => $either->whereNotNull('leads.id')->orWhereNotNull('due.customer_id'))
                ->where(fn (Builder $either) => $either->whereNull('leads.id')->orWhereNotIn('leads.id', $quiet)))
            ->when($list === 'quiet', fn (Builder $query) => $query->whereIn('leads.id', $quiet));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Customer $customer, ?Lead $lead, bool $seesChats): array
    {
        $channel = $customer->source_channel?->value ?? ($customer->instagram_handle !== null ? OrderChannel::Instagram->value : 'manual');
        $chatId = $customer->getAttribute('chat_id');
        $gap = $customer->getAttribute('due_gap');

        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'phone' => PhoneNormalizer::format($customer->phone),
            'channel' => $channel,
            'channelLabel' => $channel === 'manual' ? __('Added by hand') : __((OrderChannel::tryFrom($channel) ?? OrderChannel::Other)->label()),
            'level' => $lead?->level->value,
            'trend' => $lead?->trend,
            'stage' => $lead !== null ? __($lead->stage->label()) : null,
            'reason' => $lead !== null ? $this->reason($lead, $customer) : null,
            'stopReason' => $lead !== null ? $this->stopReason($lead) : null,
            'waiting' => $lead?->waiting_since !== null ? $this->ago($lead->waiting_since, CarbonInterface::DIFF_ABSOLUTE) : null,
            'due' => $gap !== null ? $this->rhythm->describe((float) $gap) : null,
            'lastActivity' => $lead !== null ? $this->ago($lead->last_buyer_at) : ($customer->last_contacted_at !== null ? $this->ago($customer->last_contacted_at) : null),
            'isRisky' => $customer->isRisky(),
            'refusedCount' => $customer->refused_count,
            'chatUrl' => $seesChats && $chatId !== null ? route('inbox.show', $chatId) : null,
        ];
    }

    /**
     * What the assistant (or their own words) say they want, else what they did, the strongest first.
     */
    private function reason(Lead $lead, Customer $customer): ?string
    {
        if ($customer->lead_reason !== null && $customer->lead_updated_at?->gte($lead->started_at)) {
            return $customer->lead_reason;
        }

        $type = $this->type();

        $did = collect(LeadSignal::cases())
            ->filter(fn (LeadSignal $signal): bool => $lead->has($signal) && $signal->label($type) !== null)
            ->reject(fn (LeadSignal $signal): bool => $signal === LeadSignal::NamedProduct && $lead->has(LeadSignal::ChoseProduct))
            ->take(3)
            ->map(fn (LeadSignal $signal): string => __((string) $signal->label($type)));

        return $did->isEmpty() ? null : $did->implode(' · ');
    }

    /**
     * Why they probably stopped: what they said, a sold-out size, else an answer that came late. Only once they are silent.
     */
    private function stopReason(Lead $lead): ?string
    {
        if ($lead->waiting_since !== null || $lead->last_buyer_at->gt(now()->subHours($this->type()->leadSetting('quiet_after_hours')))) {
            return null;
        }

        $signal = collect([LeadSignal::SizeUnavailable, LeadSignal::DeliveryTooExpensive, LeadSignal::TooExpensive, LeadSignal::WillThink, LeadSignal::JustLooking])
            ->first(fn (LeadSignal $signal): bool => $lead->has($signal));

        return match (true) {
            $signal !== null => __((string) $signal->stopLabel($this->type())),
            $lead->longest_wait >= (int) config('businessos.leads.late_answer_hours') * 60 => __('your answer came late'),
            default => null,
        };
    }

    private function type(): ShopType
    {
        return $this->currentShop->get()?->type() ?? ShopType::Other;
    }

    private function ago(CarbonInterface $time, int $syntax = CarbonInterface::DIFF_RELATIVE_AUTO): string
    {
        return CarbonImmutable::instance($time)->locale(app()->getLocale())->diffForHumans(['syntax' => $syntax, 'parts' => 1]);
    }
}
