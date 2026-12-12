@php
    use App\Modules\Shared\Support\Format;

    $pct = fn ($v) => rtrim(rtrim((string) $v, '0'), '.');
@endphp
<div class="mx-auto max-w-5xl space-y-5">
    <div>
        <p class="text-sm text-slate-500"><a href="{{ route('commission.plans') }}" wire:navigate class="hover:text-brand-700">Commission schemes</a></p>
        <h1 class="mt-1 text-2xl font-semibold text-slate-900">{{ $plan->name }} <span class="font-mono text-base font-normal text-slate-500">{{ $plan->code }}</span></h1>
        <p class="mt-1 text-sm text-slate-500">Commission is paid on the taxable value of invoice lines (net of discount, without GST), credited to the invoice’s salesperson. The most specific rate wins: one for the salesperson beats one for their team, which beats one for everyone; one for a product group beats one for its parent group, which beats one for every group.</p>
    </div>

    <x-status />
    @error('plan')<div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ $message }}</div>@enderror

    @foreach ($versions as $v)
        <section class="card" aria-labelledby="cv-{{ $v->id }}" wire:key="cv-{{ $v->id }}">
            <div class="card-header">
                <h2 id="cv-{{ $v->id }}" class="text-sm font-semibold text-slate-900">Version {{ $v->version }} <span class="font-normal text-slate-500">· {{ $v->label() }}</span></h2>
                <span @class(['badge', 'bg-emerald-100 text-emerald-800' => $v->state === 'published', 'bg-amber-100 text-amber-800' => $v->state === 'draft'])>{{ $v->state === 'published' ? 'Published '.Format::date($v->published_at).' by '.($v->publisher?->name ?? 'a former user') : 'Draft' }}</span>
            </div>

            @if ($v->state === 'draft' && $canEdit)
                <form wire:submit="saveDraft" class="card-body space-y-4 text-sm" novalidate>
                    <div class="grid gap-3 sm:grid-cols-3">
                        <div><label for="cv-from" class="label">From</label><input id="cv-from" type="date" wire:model="header.effective_from" class="input">@error('header.effective_from')<p class="error">{{ $message }}</p>@enderror</div>
                        <div><label for="cv-to" class="label">To <span class="font-normal text-slate-500">(blank: open)</span></label><input id="cv-to" type="date" wire:model="header.effective_to" class="input">@error('header.effective_to')<p class="error">{{ $message }}</p>@enderror</div>
                        <div><label for="cv-ret" class="label">Returns and credit notes</label><select id="cv-ret" wire:model="header.returns" class="input">@foreach ($returnsOptions as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></div>
                    </div>
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead><tr><th>Salesperson</th><th>Team</th><th>Product group</th><th class="text-right">Rate %</th><th></th></tr></thead>
                            <tbody>
                                @foreach ($rules as $i => $rule)
                                    <tr wire:key="rule-{{ $i }}">
                                        <td><label class="sr-only" for="r{{ $i }}-u">Salesperson</label><select id="r{{ $i }}-u" wire:model="rules.{{ $i }}.user_id" class="input"><option value="">Anyone</option>@foreach ($people as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>@error("rules.$i.user_id")<p class="error">{{ $message }}</p>@enderror</td>
                                        <td><label class="sr-only" for="r{{ $i }}-t">Team</label><select id="r{{ $i }}-t" wire:model="rules.{{ $i }}.sales_team_id" class="input"><option value="">Any team</option>@foreach ($teams as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>@error("rules.$i.sales_team_id")<p class="error">{{ $message }}</p>@enderror</td>
                                        <td><label class="sr-only" for="r{{ $i }}-g">Product group</label><select id="r{{ $i }}-g" wire:model="rules.{{ $i }}.item_group_id" class="input"><option value="">Every group</option>@foreach ($groups as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>@error("rules.$i.item_group_id")<p class="error">{{ $message }}</p>@enderror</td>
                                        <td><label class="sr-only" for="r{{ $i }}-r">Rate</label><input id="r{{ $i }}-r" type="text" inputmode="decimal" wire:model="rules.{{ $i }}.rate_percent" class="input text-right" placeholder="2.5">@error("rules.$i.rate_percent")<p class="error">{{ $message }}</p>@enderror</td>
                                        <td><button type="button" wire:click="removeRule({{ $i }})" class="text-xs text-rose-700 hover:underline">Remove</button></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @error('rules')<p class="error">{{ $message }}</p>@enderror
                    <div><label for="cv-notes" class="label">Notes <span class="font-normal text-slate-500">(optional)</span></label><input id="cv-notes" type="text" wire:model="header.notes" maxlength="500" class="input"></div>
                    <div class="flex flex-wrap justify-between gap-2">
                        <button type="button" wire:click="addRule" class="btn-secondary">Add a rate</button>
                        <div class="flex gap-2"><button type="submit" class="btn-secondary">Save the draft</button><button type="button" wire:click="publishDraft" wire:confirm="Publish version {{ $v->version }}? It cannot be changed afterwards." class="btn-primary">Publish</button></div>
                    </div>
                </form>
            @else
                <div class="table-wrap">
                    <table class="data-table">
                        <thead><tr><th>Salesperson</th><th>Team</th><th>Product group</th><th class="text-right">Rate</th></tr></thead>
                        <tbody>
                            @forelse ($v->rules as $rule)
                                <tr wire:key="vr-{{ $rule->id }}"><td>{{ $rule->person?->name ?? 'Anyone' }}</td><td>{{ $rule->team?->name ?? 'Any team' }}</td><td>{{ $rule->group?->name ?? 'Every group' }}</td><td class="text-right tabular-nums">{{ $pct($rule->rate_percent) }} %</td></tr>
                            @empty
                                <tr><td colspan="4" class="py-4 text-center text-slate-500">No rate yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <p class="px-5 pb-3 text-xs text-slate-500">{{ $returnsOptions[$v->returns] }}.{{ $v->notes ? ' '.$v->notes : '' }}</p>
            @endif
        </section>
    @endforeach

    @if ($canEdit && $versions->where('state', 'draft')->isEmpty())
        <div class="flex justify-end"><button type="button" wire:click="newDraft" class="btn-primary">New version (from the latest)</button></div>
    @endif
</div>
