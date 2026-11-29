<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Models\Client;
use App\Models\Edition;
use Livewire\Component;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Actions\Concerns\InteractsWithActions;

class FrontBannerPickup extends Component implements HasActions, HasForms
{
    use InteractsWithActions;
    use InteractsWithForms;

    public ?array $data = [];

    public Client $record;

    public bool $submitted = false;

    public function mount(): void
    {
        $first = $this->record->currentBannerProvisionElements()->first();
        $firstContact = $this->record->contacts()->first();

        $defaultContactText = $first?->contact_text;
        if (blank($defaultContactText) && $firstContact) {
            $defaultContactText = trim(implode(' · ', array_filter([
                $firstContact->name,
                $firstContact->phone,
            ])));
        }

        $windowDays = array_keys(Edition::currentBannersPickupWindow()['days']);
        $savedDays = data_get($first?->meta, 'pickup_days', []);
        $validSavedDays = is_array($savedDays)
            ? array_values(array_intersect($savedDays, $windowDays))
            : [];

        $this->form->fill([
            'pickup_days'      => $validSavedDays,
            'pickup_hours'     => data_get($first?->meta, 'pickup_hours'),
            'contact_location' => $first?->contact_location,
            'contact_text'     => $defaultContactText,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $window = Edition::currentBannersPickupWindow();

        return $schema
            ->components([
                Section::make('Disponibilités et lieu de récupération')
                    ->description('Ces informations nous permettent d\'organiser la tournée de récupération '.$window['label'].'.')
                    ->columns(1)
                    ->schema([
                        CheckboxList::make('pickup_days')
                            ->label('Jours possibles pour le passage')
                            ->helperText('Cochez un ou plusieurs jours qui vous conviennent (jours ouvrables). Si vous êtes ouvert le week-end, précisez-le dans les horaires.')
                            ->options($window['days'])
                            ->columns(['default' => 1, 'sm' => 2])
                            ->required(),
                        TextInput::make('pickup_hours')
                            ->label('Horaires d\'ouverture ou créneaux préférés')
                            ->placeholder('Ex. : 08h00 - 12h00 et 13h30 - 17h00')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('contact_location')
                            ->label('Lieu exact sur place')
                            ->helperText('Où notre équipe doit-elle se présenter ou récupérer le matériel ?')
                            ->placeholder('Ex. : Adresse postale / À la réception / dépôt arrière')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('contact_text')
                            ->label('Personne de contact sur place (nom et téléphone)')
                            ->placeholder('Ex. : Jean Dupont · 079 123 45 67')
                            ->required()
                            ->maxLength(255),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $data = $this->form->getState();

        $days = array_values(array_filter($data['pickup_days'] ?? []));
        $hours = trim((string) ($data['pickup_hours'] ?? ''));

        $shortDays = $days !== [] ? Edition::formatShortPickupDays($days) : null;

        $availability = collect([
            $shortDays,
            $hours !== '' ? $hours : null,
        ])->filter()->implode(' · ');

        $this->record->applyBannerPickupInfo([
            'contact_location'    => $data['contact_location'] ?? null,
            'contact_text'        => $data['contact_text'] ?? null,
            'pickup_availability' => $availability,
            'pickup_days'         => $days,
            'pickup_hours'        => $hours,
        ], fromClient: true);

        $this->submitted = true;

        Notification::make()
            ->title('Informations enregistrées')
            ->success()
            ->send();
    }

    public function render(): View
    {
        return view('livewire.front-banner-pickup', [
            'bannerElements' => $this->record->currentBannerProvisionElements(),
            'window'         => Edition::currentBannersPickupWindow(),
            'contactEmail'   => Edition::currentMeta('advertisers_email'),
        ]);
    }
}
