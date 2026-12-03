@php
    use App\Support\UserGuide;

    // Pencarian per menu: nama menu, grupnya di menu samping, kata kunci, dan judul videonya.
    $index = collect($menus)->map(fn (array $menu): array => [
        'id' => $menu['id'],
        'search' => mb_strtolower(implode(' ', [$menu['label'], $groups[$menu['group']], $menu['keywords'], ...array_column($menu['videos'], 'title')])),
    ])->values();
    $defaultMenu = collect($menus)->firstWhere('id', $defaultMenu)['id'] ?? ($menus[0]['id'] ?? null);
@endphp

<x-filament-panels::page>
    <style>
        .gd { --gd-line: var(--gray-200); --gd-soft: var(--gray-50); --gd-mute: var(--gray-500); --gd-text: var(--gray-950); --gd-body: var(--gray-700); --gd-card: #fff; --gd-accent: var(--primary-600); --gd-accent-soft: color-mix(in oklab, var(--primary-500) 12%, transparent); }
        .dark .gd { --gd-line: color-mix(in oklab, #fff 10%, transparent); --gd-soft: color-mix(in oklab, #fff 5%, transparent); --gd-mute: var(--gray-400); --gd-text: #fff; --gd-body: var(--gray-300); --gd-card: var(--gray-900); --gd-accent: var(--primary-400); --gd-accent-soft: color-mix(in oklab, var(--primary-400) 14%, transparent); }

        .gd { display: flex; flex-direction: column; gap: 1rem; }
        .gd-card { background: var(--gd-card); border: 1px solid var(--gd-line); border-radius: .75rem; min-width: 0; }
        .gd-card-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .5rem .75rem; padding: .85rem 1rem; border-bottom: 1px solid var(--gd-line); }
        .gd-card-body { padding: 1rem; }
        .gd-card-foot { padding: .75rem 1rem; border-top: 1px solid var(--gd-line); }

        .gd-search { position: relative; padding: 1rem; }
        .gd-search-field { position: relative; }
        .gd-search-field svg { position: absolute; left: .85rem; top: 50%; transform: translateY(-50%); width: 1.15rem; height: 1.15rem; color: var(--gd-mute); pointer-events: none; }
        .gd-search input { width: 100%; height: 2.75rem; padding: 0 .85rem 0 2.6rem; font-size: 1rem; border: 1px solid var(--gd-line); border-radius: .6rem; background: transparent; color: var(--gd-text); }
        .gd-search input:focus { outline: 2px solid var(--gd-accent); outline-offset: -1px; border-color: transparent; }
        .gd-options { position: absolute; left: 1rem; right: 1rem; top: calc(100% - .5rem); z-index: 30; max-height: 24rem; overflow-y: auto; padding: .35rem; background: var(--gd-card); border: 1px solid var(--gd-line); border-radius: .75rem; box-shadow: 0 12px 32px rgb(0 0 0 / .14); }
        .gd-option { display: flex; align-items: center; gap: .65rem; width: 100%; padding: .5rem .6rem; border: 0; border-radius: .5rem; background: transparent; color: var(--gd-text); text-align: left; cursor: pointer; }
        .gd-option:hover, .gd-option.is-focus { background: var(--gd-soft); }
        .gd-option-name { flex: 1; min-width: 0; font-size: .875rem; font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .gd-option-meta { flex-shrink: 0; font-size: .75rem; color: var(--gd-mute); }
        .gd-icon { display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; width: 1.9rem; height: 1.9rem; border-radius: .5rem; background: var(--gd-soft); color: var(--gd-body); }
        .gd-icon svg { width: 1.05rem; height: 1.05rem; }
        .gd-option.is-active .gd-icon, .gd-menu-title .gd-icon { background: var(--gd-accent-soft); color: var(--gd-accent); }
        .gd-empty { margin: .75rem 0; text-align: center; font-size: .8125rem; color: var(--gd-mute); }

        .gd-menu { scroll-margin-top: 5rem; transition: box-shadow .3s ease; }
        .gd-menu.is-flash { box-shadow: 0 0 0 3px var(--gd-accent); }
        .gd-menu-title { display: flex; align-items: center; gap: .65rem; margin: 0; font-size: 1rem; font-weight: 600; color: var(--gd-text); }
        .gd-tools { display: flex; flex-wrap: wrap; align-items: center; gap: .4rem; }
        .gd-badge { display: inline-flex; align-items: center; gap: .3rem; padding: .15rem .55rem; border: 1px solid var(--gd-line); border-radius: 999px; font-size: .75rem; font-weight: 500; color: var(--gd-body); font-variant-numeric: tabular-nums; }
        .gd-badge svg { width: .85rem; height: .85rem; }
        .gd-btn { display: inline-flex; align-items: center; gap: .35rem; padding: .3rem .65rem; border: 1px solid var(--gd-line); border-radius: .5rem; background: transparent; color: var(--gd-text); font-size: .78rem; font-weight: 500; cursor: pointer; }
        .gd-btn:hover { background: var(--gd-soft); }
        .gd-btn svg { width: .9rem; height: .9rem; }

        .gd-part + .gd-part { margin-top: 1.5rem; padding-top: 1.5rem; border-top: 1px solid var(--gd-line); }
        .gd-part-title { margin: 0 0 .75rem; font-size: .9375rem; font-weight: 600; color: var(--gd-text); }
        .gd-part-grid { display: grid; gap: 1rem; }
        @media (min-width: 1024px) { .gd-part-grid { grid-template-columns: minmax(0, 7fr) minmax(0, 5fr); } }
        .gd-video { border-radius: .6rem; overflow: hidden; background: #0b0b0d; }
        .gd-video video { display: block; width: 100%; height: auto; aspect-ratio: 1366 / 768; background: #0b0b0d; }
        .gd-steps { list-style: none; margin: 0; padding: 0; }
        .gd-steps button { display: flex; gap: .6rem; width: 100%; padding: .45rem .6rem; border: 0; border-radius: .5rem; background: transparent; color: var(--gd-body); font-size: .875rem; line-height: 1.45; text-align: left; align-items: baseline; cursor: pointer; }
        .gd-steps button:hover { background: var(--gd-soft); color: var(--gd-text); }
        .gd-steps button.is-current { background: var(--gd-accent-soft); color: var(--gd-text); }
        .gd-steps time { flex-shrink: 0; min-width: 2rem; font-size: .75rem; font-weight: 600; font-variant-numeric: tabular-nums; color: var(--gd-accent); }

        .gd-rules { margin: 0 0 .65rem; padding-left: 1.1rem; list-style: disc; display: flex; flex-direction: column; gap: .3rem; font-size: .8125rem; color: var(--gd-body); line-height: 1.5; }
        .gd-rules b, .gd-tip b { color: var(--gd-text); font-weight: 600; }
        .gd-label { margin: 0 0 .35rem; font-size: .75rem; font-weight: 600; color: var(--gd-mute); }
        .gd-tip { display: flex; gap: .5rem; align-items: baseline; margin: 0; font-size: .8125rem; color: var(--gd-body); line-height: 1.5; }
        .gd-tip svg { flex-shrink: 0; width: 1rem; height: 1rem; color: #d97706; transform: translateY(.15rem); }

        .gd-faq { list-style: none; margin: 0; padding: 0; }
        .gd-faq li + li { border-top: 1px solid var(--gd-line); }
        .gd-faq details { padding: .7rem 1rem; }
        .gd-faq summary { cursor: pointer; font-size: .875rem; font-weight: 500; color: var(--gd-text); }
        .gd-faq p { margin: .4rem 0 0; font-size: .85rem; color: var(--gd-body); line-height: 1.5; }
        .gd-note { margin: 0; font-size: .8125rem; color: var(--gd-mute); }
        .gd-note a { color: var(--gd-accent); font-weight: 500; }
        .gd-note a:hover { text-decoration: underline; }
    </style>

    @if ($menus === [])
        <div class="gd-card gd-card-body">
            <p class="gd-note">Video panduan belum tersedia. Jalankan perekam di <code>tools/guide-capture</code> (lihat README di folder itu).</p>
        </div>
    @else
        <div
            class="gd"
            x-data="{
                open: @js($defaultMenu),
                menus: @js($index),
                query: '',
                listOpen: false,
                focus: -1,
                times: {},
                init() {
                    const hash = location.hash.slice(1);
                    if (hash.startsWith('menu-') && this.menus.some((m) => m.id === hash.slice(5))) {
                        this.$nextTick(() => this.show(hash.slice(5), true));
                    }
                },
                matches(menu) {
                    const words = this.query.toLowerCase().trim().split(/\s+/).filter(Boolean);
                    return words.every((word) => menu.search.includes(word));
                },
                get visible() { return this.menus.filter((m) => this.matches(m)).map((m) => m.id); },
                move(step) {
                    this.listOpen = true;
                    const count = this.visible.length;
                    this.focus = count ? (this.focus + step + count) % count : -1;
                    this.$nextTick(() => this.$root.querySelector('.gd-option.is-focus')?.scrollIntoView({ block: 'nearest' }));
                },
                pick() {
                    const id = this.visible[this.focus] ?? (this.visible.length === 1 ? this.visible[0] : null);
                    if (id) this.choose(id);
                },
                choose(id) {
                    this.show(id, true);
                    this.query = '';
                    this.focus = -1;
                    this.listOpen = false;
                    this.$refs.search.blur();
                },
                show(id, scroll) {
                    this.open = id;
                    this.$root.querySelectorAll('video').forEach((video) => video.pause());
                    history.replaceState(null, '', '#menu-' + id);
                    if (!scroll) return;
                    this.$nextTick(() => {
                        const card = document.getElementById('menu-' + id);
                        card?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                        card?.classList.add('is-flash');
                        setTimeout(() => card?.classList.remove('is-flash'), 1200);
                    });
                },
                again() {
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                    this.$refs.search.focus();
                    this.listOpen = true;
                },
                // Server tanpa dukungan Range (mis. php artisan serve) tidak bisa melompat ke tengah video; video
                // panduan kecil, jadi muat utuh sekali lalu lompat.
                seek(id, t) {
                    const video = this.$refs['v-' + id];
                    const go = () => {
                        const seekable = video.seekable.length > 0 && video.seekable.end(0) > 0;
                        if (t > 0 && !seekable) {
                            video._whole = video._whole || fetch(video.querySelector('source').src)
                                .then((response) => response.blob())
                                .then((blob) => new Promise((resolve) => {
                                    video.addEventListener('loadedmetadata', resolve, { once: true });
                                    video.src = URL.createObjectURL(blob);
                                }));
                            video._whole.then(() => { video.currentTime = t; video.play().catch(() => {}); });
                            return;
                        }
                        video.currentTime = t;
                        video.play().catch(() => {});
                    };
                    if (video.readyState >= 1) go(); else { video.addEventListener('loadedmetadata', go, { once: true }); video.load(); }
                },
                isCurrent(id, start, end) {
                    const now = this.times[id];
                    return now !== undefined && now + 0.25 >= start && now + 0.25 < end;
                },
                onlyThis(video) {
                    this.$root.querySelectorAll('video').forEach((other) => { if (other !== video) other.pause(); });
                },
            }"
        >
            {{-- Kotak cari: pilih menu yang ingin dipelajari --}}
            <div class="gd-card gd-search" x-on:click.outside="listOpen = false">
                <div class="gd-search-field">
                    <x-filament::icon icon="heroicon-m-magnifying-glass" />
                    <input
                        type="search"
                        x-ref="search"
                        x-model="query"
                        placeholder="Cari menu, misalnya Aset, Pengajuan Barang, atau kop surat..."
                        aria-label="Cari menu"
                        autocomplete="off"
                        role="combobox"
                        aria-controls="guide-options"
                        :aria-expanded="listOpen"
                        x-on:focus="listOpen = true"
                        x-on:click="listOpen = true"
                        x-on:input="listOpen = true; focus = query.trim() ? 0 : -1"
                        x-on:keydown.arrow-down.prevent="move(1)"
                        x-on:keydown.arrow-up.prevent="move(-1)"
                        x-on:keydown.enter.prevent="pick()"
                        x-on:keydown.escape="listOpen = false; $el.blur()"
                    >
                </div>
                <div class="gd-options" id="guide-options" role="listbox" aria-label="Menu" x-show="listOpen" x-cloak>
                    @foreach ($menus as $menu)
                        <button
                            type="button"
                            class="gd-option"
                            role="option"
                            x-show="visible.includes(@js($menu['id']))"
                            :class="{ 'is-focus': visible[focus] === @js($menu['id']), 'is-active': open === @js($menu['id']) }"
                            :aria-selected="open === @js($menu['id'])"
                            x-on:mousedown.prevent
                            x-on:click="choose(@js($menu['id']))"
                        >
                            <span class="gd-icon"><x-filament::icon :icon="$menu['icon']" /></span>
                            <span class="gd-option-name">{{ $menu['label'] }}</span>
                            <span class="gd-option-meta">{{ $groups[$menu['group']] }} · {{ count($menu['videos']) }} video</span>
                        </button>
                    @endforeach
                    <p class="gd-empty" x-show="visible.length === 0">Menu tidak ditemukan. Coba kata lain, misalnya aset atau laporan.</p>
                </div>
            </div>

            {{-- Satu menu tampil sekaligus --}}
            @foreach ($menus as $menu)
                @php($isDefault = $menu['id'] === $defaultMenu)
                <section class="gd-card gd-menu" id="menu-{{ $menu['id'] }}" x-show="open === @js($menu['id'])" @unless ($isDefault) style="display: none" @endunless>
                    <div class="gd-card-head">
                        <h2 class="gd-menu-title">
                            <span class="gd-icon"><x-filament::icon :icon="$menu['icon']" /></span>{{ $menu['label'] }}
                        </h2>
                        <div class="gd-tools">
                            <span class="gd-badge">{{ $groups[$menu['group']] }}</span>
                            <span class="gd-badge"><x-filament::icon icon="heroicon-m-clock" />{{ UserGuide::clock($menu['duration']) }}</span>
                            <button type="button" class="gd-btn" x-on:click.stop="again()"><x-filament::icon icon="heroicon-m-squares-2x2" />Pilih menu lain</button>
                        </div>
                    </div>
                    <div class="gd-card-body">
                        @foreach ($menu['videos'] as $video)
                            <div class="gd-part">
                                <h3 class="gd-part-title">{{ count($menu['videos']) > 1 ? $loop->iteration.'. ' : '' }}{{ $video['title'] }}</h3>
                                <div class="gd-part-grid">
                                    <div class="gd-video">
                                        <video
                                            controls
                                            preload="none"
                                            playsinline
                                            x-ref="v-{{ $video['id'] }}"
                                            @if ($isDefault) poster="{{ UserGuide::videoUrl($video['id'], 'jpg') }}" @endif
                                            x-bind:poster="open === @js($menu['id']) ? @js(UserGuide::videoUrl($video['id'], 'jpg')) : null"
                                            x-on:timeupdate="times[@js($video['id'])] = $event.target.currentTime"
                                            x-on:play="onlyThis($event.target)"
                                            aria-label="Video panduan: {{ $video['title'] }}"
                                        >
                                            <source src="{{ UserGuide::videoUrl($video['id'], 'mp4') }}" type="video/mp4">
                                            Peramban Anda tidak dapat memutar video ini.
                                        </video>
                                    </div>
                                    <ol class="gd-steps" aria-label="Langkah di video {{ $video['title'] }}">
                                        @foreach ($video['chapters'] as $chapter)
                                            @php($end = $video['chapters'][$loop->index + 1]['t'] ?? 1e9)
                                            <li>
                                                <button
                                                    type="button"
                                                    x-on:click="seek(@js($video['id']), {{ $chapter['t'] }})"
                                                    :class="{ 'is-current': isCurrent(@js($video['id']), {{ $chapter['t'] }}, {{ $end }}) }"
                                                >
                                                    <time>{{ UserGuide::clock($chapter['t']) }}</time><span>{{ $chapter['label'] }}</span>
                                                </button>
                                            </li>
                                        @endforeach
                                    </ol>
                                </div>
                            </div>
                        @endforeach
                    </div>
                    <div class="gd-card-foot">
                        @if ($menu['rules'] !== [])
                            <p class="gd-label">Perlu diketahui</p>
                            <ul class="gd-rules">
                                @foreach ($menu['rules'] as $rule)
                                    <li>{!! $rule !!}</li>
                                @endforeach
                            </ul>
                        @endif
                        <p class="gd-tip"><x-filament::icon icon="heroicon-m-light-bulb" /><span>{!! $menu['tip'] !!}</span></p>
                    </div>
                </section>
            @endforeach

            <section class="gd-card" id="masalah-umum">
                <div class="gd-card-head">
                    <h2 class="gd-menu-title">Masalah umum</h2>
                </div>
                <ul class="gd-faq">
                    @foreach ($faq as [$question, $answer])
                        <li>
                            <details>
                                <summary>{{ $question }}</summary>
                                <p>{{ $answer }}</p>
                            </details>
                        </li>
                    @endforeach
                </ul>
            </section>

            @if ($technicalDocsUrl)
                <p class="gd-note">Untuk developer dan pengelola server: <a href="{{ $technicalDocsUrl }}">Dokumentasi Teknis</a>.</p>
            @endif
        </div>
    @endif
</x-filament-panels::page>
