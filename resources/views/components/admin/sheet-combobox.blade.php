@props([
    'options' => [],
    'value' => null,
    'display' => '',
    'placeholder' => '',
    'action',
    'arguments' => [],
    'label' => '',
    'inputClass' => '',
    'freeText' => false,
])

{{--
    Type-or-pick box for the vehicle schedule (plate, driver code, driver name).

    Typing filters the list; Enter, a click or leaving the box picks the matching option and calls
    the Livewire action with the given arguments followed by the option's value. With free-text,
    text that matches no option is sent as typed (and a box without options is a plain text cell);
    otherwise it is not saved: the box flashes red and goes back to what the row holds.

    The list stays inside the cell (so it goes away with the row) but is placed with fixed positioning
    under the box, so the table's scroll area cannot clip it.

    Each option: ['value' => string, 'label' => string, 'hint' => ?string, 'keywords' => ?string,
    'tags' => list<array{text: string, tone: string}>].
--}}
@php
    $listId = 'sheet-combobox-'.str()->random(8);
    $normalize = fn (string $text): string => mb_strtolower(preg_replace('/[\s\-·().#]+/u', '', $text) ?? $text);
    $tagTones = [
        'green' => 'border-green-200 bg-green-50 text-green-700 dark:border-green-500/40 dark:bg-green-500/10 dark:text-green-300',
        'emerald' => 'border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-500/40 dark:bg-emerald-500/10 dark:text-emerald-300',
        'yellow' => 'border-yellow-300 bg-yellow-100 text-yellow-800 dark:border-yellow-500/40 dark:bg-yellow-500/10 dark:text-yellow-300',
        'amber' => 'border-amber-200 bg-amber-50 text-amber-700 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-300',
        'red' => 'border-red-200 bg-red-50 text-red-700 dark:border-red-500/40 dark:bg-red-500/10 dark:text-red-300',
        'blue' => 'border-blue-200 bg-blue-50 text-blue-700 dark:border-blue-500/40 dark:bg-blue-500/10 dark:text-blue-300',
        'gray' => 'border-zinc-200 bg-zinc-50 text-zinc-500 dark:border-zinc-600 dark:bg-zinc-700/40 dark:text-zinc-300',
    ];
@endphp

<div
    x-data="{
        open: false,
        filtering: false,
        text: @js($display),
        active: -1,
        invalid: false,
        navigated: false,
        freeText: @js((bool) $freeText),
        hasOptions: @js($options !== []),
        normalize(text) {
            return (text ?? '').toLowerCase().replace(/[\s\-·().#]+/gu, '');
        },
        options() {
            return [...(document.getElementById(@js($listId))?.querySelectorAll('[data-option]') ?? [])];
        },
        matches(search) {
            return ! this.filtering || search.includes(this.normalize(this.text));
        },
        visible() {
            return this.options().filter((option) => this.matches(option.dataset.search));
        },
        position: {},
        place() {
            const box = this.$refs.input.getBoundingClientRect();
            this.position = { top: (box.bottom + 4) + 'px', left: box.left + 'px', width: Math.max(box.width, 224) + 'px' };
        },
        sync() {
            this.text = this.$root.dataset.display;
        },
        show() {
            this.sync();
            this.filtering = false;
            this.navigated = false;
            this.place();
            this.open = this.hasOptions;
            this.active = this.visible().findIndex((option) => option.dataset.value === this.$root.dataset.value);
            this.$nextTick(() => this.$refs.input.select());
        },
        typed() {
            this.filtering = true;
            this.place();
            this.open = this.hasOptions;
            this.invalid = false;
            this.navigated = false;
            this.active = this.freeText ? -1 : 0;
        },
        move(step) {
            if (! this.open) return this.show();
            this.navigated = true;
            const count = this.visible().length;
            if (count === 0) return;
            this.active = (this.active + step + count) % count;
            this.visible()[this.active]?.scrollIntoView({ block: 'nearest' });
        },
        pick(option) {
            this.open = false;
            this.filtering = false;
            this.text = option.dataset.display;
            if (option.dataset.value === this.$root.dataset.value && option.dataset.display === this.$root.dataset.display) return;
            this.send(option.dataset.value);
        },
        send(value) {
            this.open = false;
            this.filtering = false;
            $wire.call(@js($action), ...@js(array_values($arguments)), value)
                .then(() => this.$nextTick(() => this.sync()));
        },
        enter() {
            const option = this.open && (this.navigated || ! this.freeText) ? this.visible()[this.active] : null;
            option ? this.pick(option) : this.resolve();
        },
        resolve() {
            if (! this.open && ! this.filtering) return;
            this.open = false;
            if (! this.filtering || this.text === this.$root.dataset.display) {
                this.filtering = false;
                return this.sync();
            }
            const typed = this.normalize(this.text);
            const exact = this.options().find((option) => option.dataset.keys.split('|').includes(typed));
            const candidates = this.visible();
            if (exact) return this.pick(exact);
            if (this.freeText) return this.send(this.text.trim());
            if (candidates.length === 1) return this.pick(candidates[0]);
            this.filtering = false;
            this.invalid = true;
            setTimeout(() => this.invalid = false, 1500);
            this.sync();
        },
        cancel() {
            this.open = false;
            this.filtering = false;
            this.sync();
        },
    }"
    data-value="{{ $value }}"
    data-display="{{ $display }}"
    {{ $attributes->class('relative') }}
>
    <div class="relative flex items-center">
        <input
            type="text"
            x-ref="input"
            x-model="text"
            x-on:focus="show()"
            x-on:click="open || show()"
            x-on:input="typed()"
            x-on:keydown.arrow-down.prevent="move(1)"
            x-on:keydown.arrow-up.prevent="move(-1)"
            x-on:keydown.enter.prevent="enter(); $refs.input.blur()"
            x-on:keydown.escape.stop="cancel(); $refs.input.blur()"
            x-on:keydown.tab="resolve()"
            x-on:blur="resolve()"
            x-bind:class="invalid && 'border-red-500! bg-red-50! dark:bg-red-500/10!'"
            x-bind:aria-expanded="open"
            value="{{ $display }}"
            placeholder="{{ $placeholder }}"
            aria-label="{{ $label }}"
            @if ($options !== [])
                role="combobox"
                aria-autocomplete="list"
                aria-controls="{{ $listId }}"
            @endif
            autocomplete="off"
            spellcheck="false"
            @class([
                'w-full min-w-0 rounded-md border border-transparent bg-transparent py-1 ps-1 text-center placeholder:font-normal placeholder:text-zinc-400 hover:border-zinc-400 focus:border-blue-500 focus:bg-white focus:outline-none print:pe-1 dark:focus:bg-zinc-900',
                $options !== [] ? 'pe-5' : 'pe-1',
                $inputClass,
            ])
        />
        @if ($options !== [])
            <span class="pointer-events-none absolute end-1 text-[10px] text-zinc-400 print:hidden" aria-hidden="true">▾</span>
        @endif
    </div>
    <p x-cloak x-show="invalid" class="mt-0.5 text-[11px] font-semibold text-red-600 print:hidden">{{ __('No matching item — nothing was changed') }}</p>

    @if ($options !== [])
        <ul
            id="{{ $listId }}"
            x-cloak
            x-show="open"
            x-on:scroll.window.capture="open && $event.target !== $el && place()"
            x-on:resize.window="open && place()"
            role="listbox"
            class="fixed z-50 max-h-72 print:hidden min-w-56 overflow-y-auto rounded-xl border border-zinc-200 bg-white p-1 text-sm shadow-lg dark:border-zinc-700 dark:bg-zinc-800"
            x-bind:style="position"
        >
            @foreach ($options as $option)
                @php
                    $keys = collect([$option['label'], $option['hint'] ?? null, ...explode('|', $option['keywords'] ?? '')])
                        ->filter()
                        ->map($normalize)
                        ->unique()
                        ->implode('|');
                @endphp
                <li
                    data-option
                    data-value="{{ $option['value'] }}"
                    data-display="{{ $option['label'] }}"
                    data-keys="{{ $keys }}"
                    data-search="{{ $keys }}"
                    role="option"
                    x-show="matches($el.dataset.search)"
                    x-on:mousedown.prevent="pick($el)"
                    x-on:mousemove="active = visible().indexOf($el)"
                    x-bind:aria-selected="visible()[active] === $el"
                    x-bind:class="visible()[active] === $el ? 'bg-blue-50 dark:bg-blue-500/20' : ''"
                    @class([
                        'flex cursor-pointer items-center justify-between gap-2 rounded-lg px-3 py-2 text-start text-zinc-800 dark:text-zinc-100',
                        'font-bold' => (string) $option['value'] === (string) $value,
                    ])
                >
                    <span class="min-w-0">{{ $option['label'] }}</span>
                    <span class="flex shrink-0 items-center gap-1">
                        @if (! empty($option['hint']))
                            <span class="text-xs text-zinc-500 dark:text-zinc-400">{{ $option['hint'] }}</span>
                        @endif
                        @foreach ($option['tags'] ?? [] as $tag)
                            <span class="rounded-md border px-1.5 py-0.5 text-[11px] font-semibold {{ $tagTones[$tag['tone']] ?? $tagTones['gray'] }}">{{ $tag['text'] }}</span>
                        @endforeach
                    </span>
                </li>
            @endforeach
            <li x-show="filtering && visible().length === 0" class="px-3 py-2 text-xs text-zinc-500">{{ __('No matching item') }}</li>
        </ul>
    @endif
</div>
