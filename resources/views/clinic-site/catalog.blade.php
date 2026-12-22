{{--
    A clinic website's services and doctors. The same markup goes into the published page (ClinicSiteBundle) and is served
    on its own (/storefront/{name}/clinic.html), which the page loads to show today's prices without publishing again.
    The data-search / data-doctors attributes feed the page's search box; data-count-* feed its trust strip.
    Expects: $bookUrl, $services (category => list of services), $doctors, $locale, and optionally $sections (services, doctors:
    bool; a section switched off is left out, or in a preview kept and marked data-off) and $preview.
--}}
@php
    $say = fn (string $key, array $replace = []): string => isset($site) ? $site->t($key, $replace) : __($key, $replace);
    $sections = $sections ?? [];
    $preview = $preview ?? false;
    $showServices = $sections['services'] ?? true;
    $showDoctors = $sections['doctors'] ?? true;
    $canBook = $canBook ?? true;
@endphp
<div class="catalog"@if (! $canBook) data-booking="off"@endif data-count-services="{{ collect($services)->flatten(1)->count() }}" data-count-doctors="{{ count($doctors) }}" data-count-languages="{{ collect($doctors)->pluck('languages')->filter()->flatMap(fn (string $languages): array => explode(' · ', $languages))->unique()->count() }}">
{{-- Here, not in base-css: this part is fetched live, so a site published before there were sales still shows them properly. --}}
@if (collect($services)->flatten(1)->contains(fn (array $one): bool => $one['was'] !== null))
    <style>
        .row-was { color: var(--muted); font-weight: 500; margin-right: 6px; }
        .row-sale { display: inline-block; margin-right: 8px; padding: 2px 8px; border-radius: 99px; background: color-mix(in srgb, var(--accent) 16%, transparent); color: var(--accent-ink); font-size: .75rem; font-weight: 700; }
    </style>
@endif
    @if (count($services) > 0 && ($preview || $showServices))
        <section class="section" id="services" aria-labelledby="services-title" data-group-section data-section="services"@if (! $showServices) data-off @endif>
            <div class="wrap">
                <h2 class="section-title reveal" id="services-title">{{ __('Services') }}</h2>
                @php $offering = collect($doctors)->filter(fn (array $doctor): bool => collect($services)->flatten(1)->contains(fn (array $service): bool => in_array($doctor['id'], $service['doctorIds'], true))); @endphp
                @if ($offering->count() > 1)
                    <div class="doctor-filter reveal" role="group" aria-label="{{ $say('Choose doctor') }}" data-doctor-filter>
                        <button type="button" class="chip" aria-pressed="true" data-pick="">{{ $say('Any doctor') }}</button>
                        @foreach ($offering as $doctor)
                            <button type="button" class="chip" aria-pressed="false" data-pick="{{ $doctor['id'] }}">{{ $doctor['name'] }}</button>
                        @endforeach
                    </div>
                @endif
                @foreach ($services as $category => $items)
                    <div class="group" data-group>
                        @if ($category !== '')
                            <h3 class="group-title reveal">{{ $category }}</h3>
                        @endif
                        <ul class="list reveal">
                            @foreach ($items as $service)
                                <li data-item data-search="{{ mb_strtolower(trim($service['name'].' '.$service['includes'].' '.$service['description'].' '.$category)) }}" data-doctors="{{ mb_strtolower((string) $service['doctors']) }}" data-doctor-ids="{{ implode(',', $service['doctorIds']) }}">
                                    <{{ $canBook ? 'a' : 'div' }} class="row"@if ($canBook) data-book data-service="{{ $service['id'] }}" href="{{ $bookUrl }}"@endif>
                                        <span class="row-main">
                                            <span class="row-title">{{ $service['name'] }}</span>
                                            @if ($service['includes'])
                                                <span class="row-text">{{ $service['includes'] }}</span>
                                            @endif
                                            @if ($service['description'])
                                                <span class="row-text">{{ $service['description'] }}</span>
                                            @endif
                                            @if ($service['duration'])
                                                <span class="row-meta"><span>{{ $service['duration'] }}</span></span>
                                            @endif
                                        </span>
                                        <span class="row-side">
                                            @if ($service['price'])
                                                <span class="row-price">@if ($service['was'])<span class="row-sale">{{ __('Sale') }}</span> <s class="row-was">{{ $service['was'] }}</s> @endif{{ $service['price'] }}</span>
                                            @endif
                                            @if ($canBook)
                                                <svg class="chev" width="8" height="14" viewBox="0 0 8 14" aria-hidden="true"><path d="M1 1l6 6-6 6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                            @endif
                                        </span>
                                        @if ($canBook)
                                            <span class="sr-only">{{ __('Book') }}</span>
                                        @endif
                                    </{{ $canBook ? 'a' : 'div' }}>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    @if (count($doctors) > 0 && ($preview || $showDoctors))
        <section class="section" id="doctors" aria-labelledby="doctors-title" data-group-section data-section="doctors"@if (! $showDoctors) data-off @endif>
            <div class="wrap">
                <h2 class="section-title reveal" id="doctors-title">{{ $say('Our doctors') }}</h2>
            </div>
            <div class="wrap wrap-rail">
                <ul class="doctors">
                    @foreach ($doctors as $doctor)
                        <li class="doctor reveal" data-item data-doctor-id="{{ $doctor['id'] }}" data-name="{{ mb_strtolower($doctor['name']) }}" data-search="{{ mb_strtolower(trim($doctor['name'].' '.$doctor['specialty'].' '.$doctor['languages'])) }}">
                            <div class="portrait">
                                @if ($doctor['photoUrl'])
                                    <img src="{{ $doctor['photoUrl'] }}" alt="{{ $doctor['name'] }}" width="400" height="500" loading="lazy">
                                @else
                                    <span class="initial" aria-hidden="true">{{ mb_strtoupper(mb_substr($doctor['name'], 0, 1)) }}</span>
                                @endif
                            </div>
                            <div class="doctor-body">
                                <h3 class="doctor-name">{{ $doctor['name'] }}</h3>
                                @if ($doctor['specialty'])
                                    <p class="doctor-specialty">{{ $doctor['specialty'] }}</p>
                                @endif
                                @if ($doctor['experience'] || $doctor['languages'])
                                    <p class="row-meta">
                                        @if ($doctor['experience'])
                                            <span>{{ $doctor['experience'] }}</span>
                                        @endif
                                        @if ($doctor['languages'])
                                            <span>{{ $doctor['languages'] }}</span>
                                        @endif
                                    </p>
                                @endif
                                @if ($doctor['bio'])
                                    <p class="doctor-bio">{{ $doctor['bio'] }}</p>
                                @endif
                                @if ($canBook)
                                    <a class="text-link" data-book data-doctor="{{ $doctor['id'] }}" href="{{ $bookUrl }}">{{ __('Book with :name', ['name' => collect(preg_split('/\s+/u', trim($doctor['name'])))->reject(fn (string $word): bool => in_array(mb_strtolower($word), ['dr', 'dr.', 'doctor', 'ექიმი'], true))->first() ?? $doctor['name']]) }}</a>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            </div>
        </section>
    @endif
</div>
