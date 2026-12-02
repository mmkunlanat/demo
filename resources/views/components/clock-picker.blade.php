@props([
    'label' => null,
    'placeholder' => '--:--',
    'name' => null,
    'clearable' => false,
    'appearance' => 'default',
    'floating' => false,
])

{{--
    24-hour clock picker.

    Binds to Livewire / Alpine through x-modelable, so it is used like a native input:
    <x-clock-picker wire:model="form.departure_time" name="form.departure_time" :label="__('Departure')" />

    appearance="boxed" shows the time centred in bold with a clock / "น." add-on on the right
    (used by the booker's new request form); every other page keeps the default look.

    floating moves the dial to <body> and anchors it under the field, so it is not clipped
    inside scrolling or overflow-hidden containers such as a table.
--}}
<div
    x-data="{
        value: null,
        open: false,
        mode: 'hour',
        hour: null,
        minute: null,
        outerHours: [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11],
        innerHours: [12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23],
        minutes: [0, 5, 10, 15, 20, 25, 30, 35, 40, 45, 50, 55],
        init() {
            this.sync(this.value);
            this.$watch('value', (time) => this.sync(time));
        },
        pad(number) {
            return String(number).padStart(2, '0');
        },
        sync(time) {
            const match = /^([01]\d|2[0-3]):([0-5]\d)$/.exec(time ?? '');
            this.hour = match ? Number(match[1]) : null;
            this.minute = match ? Number(match[2]) : null;
        },
        commit() {
            if (this.hour === null) return;
            this.value = this.pad(this.hour) + ':' + this.pad(this.minute ?? 0);
        },
        toggle() {
            this.open ? this.close() : this.show();
        },
        show() {
            this.mode = 'hour';
            this.open = true;
        },
        close() {
            this.open = false;
        },
        pickHour(hour) {
            this.hour = hour;
            this.minute ??= 0;
            this.commit();
            this.mode = 'minute';
        },
        pickMinute(minute) {
            this.minute = minute;
            this.commit();
        },
        nudgeMinute(step) {
            if (this.hour === null) this.hour = 0;
            this.minute = ((this.minute ?? 0) + step + 60) % 60;
            this.commit();
        },
        useCurrentTime() {
            const now = new Date();
            this.hour = now.getHours();
            this.minute = now.getMinutes();
            this.commit();
        },
        clear() {
            this.value = null;
            this.close();
        },
        point(index, radius) {
            const angle = index * 30 * Math.PI / 180;
            return { x: 50 + radius * Math.sin(angle), y: 50 - radius * Math.cos(angle) };
        },
        place(index, radius) {
            const { x, y } = this.point(index, radius);
            return `left: ${x}%; top: ${y}%`;
        },
        get hand() {
            if (this.mode === 'hour') {
                if (this.hour === null) return null;
                return this.point(this.hour % 12, this.hour >= 12 ? 26 : 40);
            }
            if (this.minute === null) return null;
            return this.point(this.minute / 5, 40);
        },
    }"
    x-modelable="value"
    x-on:keydown.escape.stop="close()"
    @if ($floating)
        x-on:click.window="if (open && ! $el.contains($event.target) && ! $event.target.closest('[data-clock-picker-panel]')) close()"
    @else
        x-on:click.outside="close()"
    @endif
    {{ $attributes->class('relative grid gap-2') }}
    data-clock-picker
>
    @if ($label)
        <flux:label>{{ $label }}</flux:label>
    @endif

    @if ($appearance === 'boxed')
        <button
            type="button"
            x-ref="trigger"
            x-on:click="toggle()"
            x-bind:aria-expanded="open"
            aria-haspopup="dialog"
            @class([
                'flex h-10 w-full items-stretch overflow-hidden rounded-lg border bg-white text-base shadow-xs sm:text-sm dark:bg-white/10',
                'border-zinc-200 border-b-zinc-300/80 dark:border-white/10' => ! ($name && $errors->has($name)),
                'border-red-500' => $name && $errors->has($name),
            ])
        >
            <span
                class="flex flex-1 items-center justify-center px-3 font-semibold tabular-nums"
                x-bind:class="value ? 'text-zinc-900 dark:text-white' : 'text-zinc-400 font-normal'"
                x-text="value || @js($placeholder)"
            ></span>
            <span class="flex items-center gap-1 border-s border-zinc-200 bg-zinc-50 px-3 text-xs font-medium text-zinc-500 dark:border-white/10 dark:bg-white/5 dark:text-zinc-300">
                <flux:icon.clock variant="micro" />
                {{ __('hrs.') }}
            </span>
        </button>
    @else
        <button
            type="button"
            x-ref="trigger"
            x-on:click="toggle()"
            x-bind:aria-expanded="open"
            aria-haspopup="dialog"
            @class([
                'flex h-10 w-full items-center gap-2 rounded-lg border bg-white px-3 text-start text-base shadow-xs sm:text-sm dark:bg-white/10',
                'border-zinc-200 border-b-zinc-300/80 dark:border-white/10' => ! ($name && $errors->has($name)),
                'border-red-500' => $name && $errors->has($name),
            ])
        >
            <flux:icon.clock variant="mini" class="text-zinc-400" />
            <span
                class="flex-1 font-mono tabular-nums"
                x-bind:class="value ? 'text-zinc-800 dark:text-white' : 'text-zinc-400'"
                x-text="value || @js($placeholder)"
            ></span>
            <span class="text-xs text-zinc-400">24h</span>
        </button>
    @endif

    @if ($floating)
        <template x-teleport="body">
    @endif
    <div
        x-cloak
        x-show="open"
        x-transition.origin.top
        role="dialog"
        aria-label="{{ __('Choose time') }}"
        @if ($floating)
            x-anchor.bottom-start.offset.8="$refs.trigger"
            x-on:keydown.escape.stop="close()"
            data-clock-picker-panel
            class="z-50 w-72 rounded-xl border border-zinc-200 bg-white p-4 shadow-lg dark:border-zinc-700 dark:bg-zinc-800"
        @else
            class="absolute top-full left-0 z-50 mt-2 w-72 rounded-xl border border-zinc-200 bg-white p-4 shadow-lg dark:border-zinc-700 dark:bg-zinc-800"
        @endif
    >
        {{-- Read-out: click hour / minute to switch the dial --}}
        <div class="mb-3 flex items-center justify-center gap-1 font-mono text-4xl tabular-nums">
            <button
                type="button"
                x-on:click="mode = 'hour'"
                class="rounded-md px-2"
                x-bind:class="mode === 'hour' ? 'bg-zinc-800 text-white dark:bg-white dark:text-zinc-800' : 'text-zinc-500 hover:bg-zinc-100 dark:hover:bg-zinc-700'"
                x-text="hour === null ? '--' : pad(hour)"
            ></button>
            <span class="text-zinc-400">:</span>
            <button
                type="button"
                x-on:click="mode = 'minute'"
                class="rounded-md px-2"
                x-bind:class="mode === 'minute' ? 'bg-zinc-800 text-white dark:bg-white dark:text-zinc-800' : 'text-zinc-500 hover:bg-zinc-100 dark:hover:bg-zinc-700'"
                x-text="minute === null ? '--' : pad(minute)"
            ></button>
        </div>

        {{-- Dial --}}
        <div class="relative mx-auto aspect-square w-full rounded-full bg-zinc-100 dark:bg-zinc-900">
            <svg viewBox="0 0 100 100" class="pointer-events-none absolute inset-0 size-full" aria-hidden="true">
                <circle cx="50" cy="50" r="1.5" class="fill-zinc-800 dark:fill-white" />
                <template x-if="hand">
                    <line x1="50" y1="50" x-bind:x2="hand.x" x-bind:y2="hand.y" stroke-width="0.8" class="stroke-zinc-800 dark:stroke-white" />
                </template>
            </svg>

            <template x-if="mode === 'hour'">
                <div>
                    <template x-for="(h, index) in outerHours" :key="'outer-' + h">
                        <button
                            type="button"
                            x-on:click="pickHour(h)"
                            x-bind:style="place(index, 40)"
                            x-bind:class="hour === h ? 'bg-zinc-800 text-white dark:bg-white dark:text-zinc-800' : 'text-zinc-700 hover:bg-zinc-200 dark:text-zinc-200 dark:hover:bg-zinc-700'"
                            class="absolute flex size-8 -translate-x-1/2 -translate-y-1/2 items-center justify-center rounded-full text-sm font-medium tabular-nums"
                            x-text="pad(h)"
                        ></button>
                    </template>
                    <template x-for="(h, index) in innerHours" :key="'inner-' + h">
                        <button
                            type="button"
                            x-on:click="pickHour(h)"
                            x-bind:style="place(index, 26)"
                            x-bind:class="hour === h ? 'bg-zinc-800 text-white dark:bg-white dark:text-zinc-800' : 'text-zinc-500 hover:bg-zinc-200 dark:text-zinc-400 dark:hover:bg-zinc-700'"
                            class="absolute flex size-7 -translate-x-1/2 -translate-y-1/2 items-center justify-center rounded-full text-xs tabular-nums"
                            x-text="pad(h)"
                        ></button>
                    </template>
                </div>
            </template>

            <template x-if="mode === 'minute'">
                <div>
                    <template x-for="(m, index) in minutes" :key="'minute-' + m">
                        <button
                            type="button"
                            x-on:click="pickMinute(m)"
                            x-bind:style="place(index, 40)"
                            x-bind:class="minute === m ? 'bg-zinc-800 text-white dark:bg-white dark:text-zinc-800' : 'text-zinc-700 hover:bg-zinc-200 dark:text-zinc-200 dark:hover:bg-zinc-700'"
                            class="absolute flex size-8 -translate-x-1/2 -translate-y-1/2 items-center justify-center rounded-full text-sm font-medium tabular-nums"
                            x-text="pad(m)"
                        ></button>
                    </template>
                </div>
            </template>
        </div>

        {{-- Fine minute adjustment + actions --}}
        <div class="mt-3 flex items-center justify-between gap-2">
            <div class="flex items-center gap-1" x-show="mode === 'minute'">
                <flux:button size="xs" variant="ghost" icon="minus" x-on:click="nudgeMinute(-1)" :aria-label="__('One minute earlier')" />
                <flux:button size="xs" variant="ghost" icon="plus" x-on:click="nudgeMinute(1)" :aria-label="__('One minute later')" />
            </div>
            <flux:button size="xs" variant="ghost" x-show="mode === 'hour'" x-on:click="useCurrentTime()">{{ __('Now') }}</flux:button>

            <div class="flex items-center gap-1">
                @if ($clearable)
                    <flux:button size="xs" variant="ghost" x-on:click="clear()">{{ __('Clear') }}</flux:button>
                @endif
                <flux:button size="xs" variant="primary" x-on:click="close()">{{ __('Done') }}</flux:button>
            </div>
        </div>
    </div>
    @if ($floating)
        </template>
    @endif

    @if ($name)
        <flux:error :name="$name" />
    @endif
</div>
