<div class="relative w-full max-w-2xl px-6 mx-auto my-8">

    <span class="text-white text-xs font-medium me-2 px-2.5 py-0.5 rounded" style="background-color:{{ $record->category?->color ?? '#1e40af' }};">
        {{ $record->category?->name ?? 'Partenaire' }}
    </span>
    <h1 class="mb-2 mt-2 text-2xl tracking-tight font-bold lg:text-3xl text-gray-900 dark:text-white">
        {{ $record->name }}
    </h1>
    <p class="mb-6 text-gray-600 dark:text-gray-300">
        Récupération des banderoles · Passage prévu {{ $window['label'] }}
    </p>

    <div class="grid md:grid-cols-2 gap-4 mb-6">
        <div class="space-y-2 rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
            <h2 class="text-base font-semibold text-gray-900 dark:text-white">Matériel à récupérer</h2>
            @if ($bannerElements->isEmpty())
                <p class="text-sm text-gray-500 dark:text-gray-400">Aucune banderole enregistrée pour cette édition.</p>
            @else
                <ul class="space-y-1 text-sm text-gray-700 dark:text-gray-300">
                    @foreach ($bannerElements as $pe)
                        <li>
                            @if ($pe->numeric_indicator)
                                <strong>{{ $pe->numeric_indicator }}×</strong>
                            @endif
                            {{ $pe->provision?->description ?? $pe->provision?->name }}
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>

        <div class="space-y-2 rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-700 dark:bg-gray-800">
            <h2 class="text-base font-semibold text-gray-900 dark:text-white">Adresse connue</h2>
            <p class="text-sm text-gray-700 dark:text-gray-300">
                {{ $record->long_name ?? $record->name }}<br>
                @if ($record->address)
                    {{ $record->address }}<br>
                @endif
                @if ($record->postal_code || $record->locality)
                    {{ $record->postal_code }} {{ $record->locality }}
                @endif
            </p>
        </div>
    </div>

    @if ($submitted)
        <div class="rounded-lg border border-green-200 bg-green-50 p-6 text-green-900 dark:border-green-800 dark:bg-green-900/30 dark:text-green-100 mb-6">
            <h2 class="text-lg font-semibold mb-2">Merci ! Vos informations ont bien été enregistrées.</h2>
            <p class="text-sm mb-4">
                Notre équipe prendra en compte vos disponibilités pour organiser le passage {{ $window['label'] }}.
            </p>
            <x-filament::button
                type="button"
                color="gray"
                size="sm"
                wire:click="$set('submitted', false)"
            >
                Modifier mes informations
            </x-filament::button>
        </div>
    @elseif ($bannerElements->isNotEmpty())
        <form wire:submit="save" class="space-y-6">
            {{ $this->form }}

            <div class="flex items-center justify-between gap-4">
                <x-filament::button
                    type="submit"
                    size="xl"
                    color="primary"
                >
                    Enregistrer mes disponibilités
                </x-filament::button>

                <a href="mailto:{{ $contactEmail }}" class="text-sm text-gray-600 underline hover:text-gray-900 dark:text-gray-400">
                    Une question ? Écrivez-nous
                </a>
            </div>
        </form>
    @endif

    <x-filament-actions::modals />
</div>
