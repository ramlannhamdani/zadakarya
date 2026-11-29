@props(['clients'])

<ul {{ $attributes->class(['grid grid-cols-2 gap-3 sm:grid-cols-3 sm:gap-4 lg:grid-cols-5']) }} aria-label="Daftar klien Zada Karya">
    @foreach($clients as $client)
        <li class="client-logo-card min-w-0">
            @if($client->website_url)
                <a href="{{ $client->website_url }}" target="_blank" rel="noopener noreferrer"
                   aria-label="Kunjungi situs {{ $client->name }} (tab baru)"
                   class="group flex h-full flex-col items-center rounded-2xl border border-line bg-white px-4 py-6 text-center transition duration-200 hover:border-brand-600/40 hover:shadow-sm focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-brand-600 sm:px-5 sm:py-8">
            @else
                <div class="flex h-full flex-col items-center rounded-2xl border border-line bg-white px-4 py-6 text-center sm:px-5 sm:py-8">
            @endif
                    <div class="flex h-24 w-full items-center justify-center sm:h-28" data-reveal style="transition-delay: {{ ($loop->index % 5) * 90 }}ms">
                        <img src="{{ \App\Support\ClientLogo::url($client->logo_path) }}" alt="Logo {{ $client->name }}" loading="lazy"
                             class="client-logo-image h-full w-full object-contain">
                    </div>
                    <p class="mt-5 w-full break-words border-t border-line pt-4 text-xs font-semibold leading-relaxed text-ink sm:text-sm">{{ $client->name }}</p>
            @if($client->website_url)
                </a>
            @else
                </div>
            @endif
        </li>
    @endforeach
</ul>
