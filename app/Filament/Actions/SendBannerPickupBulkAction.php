<?php

declare(strict_types=1);

namespace App\Filament\Actions;

use Closure;
use Throwable;
use App\Models\Client;
use Illuminate\Support\Carbon;
use App\Models\ProvisionElement;
use Filament\Actions\BulkAction;
use Filament\Schemas\Components\Text;
use Filament\Forms\Components\CheckboxList;
use Illuminate\Database\Eloquent\Collection;
use App\Filament\Actions\Support\BulkMailReport;
use App\Notifications\ClientBannerPickupRequest;
use App\Notifications\ClientBannerPickupRelaunch;
use App\Filament\Actions\Support\BulkInvoicePreview;

/**
 * Envoie les demandes (ou relances) de récupération des banderoles avec modale d'aperçu et
 * sélection des destinataires, sur le même modèle que SendVipInvitationBulkAction.
 */
class SendBannerPickupBulkAction extends BulkAction
{
    protected ?Closure $clientResolver = null;

    protected bool $isRelaunch = false;

    public static function getDefaultName(): ?string
    {
        return 'sendBannerPickup';
    }

    public function clientUsing(?Closure $callback): static
    {
        $this->clientResolver = $callback;

        return $this;
    }

    /**
     * Déduplique les enregistrements sélectionnés par client.
     *
     * @return \Illuminate\Support\Collection<int, Client>
     */
    protected function resolveUniqueClients(Collection $records): \Illuminate\Support\Collection
    {
        return $records
            ->map(fn ($record) => $this->clientResolver ? ($this->clientResolver)($record) : $record)
            ->filter(fn ($client): bool => $client instanceof Client)
            ->unique('id')
            ->values();
    }

    /**
     * Évalue l'éligibilité et les informations d'aperçu d'un client.
     *
     * @return array{label: string, client: Client, email: ?string, disabled: ?string, warning: ?string, checked: bool, description: string}
     */
    public function assessClient(Client $client): array
    {
        $banners = $client->currentBannerProvisionElements();
        $email = filled($client->contactEmail ?? $client->email)
            ? (string) ($client->contactEmail ?? $client->email)
            : null;

        $disabled = null;
        $warning = null;
        $info = [];

        if ($banners->isEmpty()) {
            $disabled = 'pas de banderole pour cette édition';
        } elseif ($email === null) {
            $disabled = 'pas d\'e-mail';
        } else {
            $summary = $banners->map(function (ProvisionElement $pe): string {
                $qty = ($pe->numeric_indicator !== null && $pe->numeric_indicator !== '')
                    ? $pe->numeric_indicator.'× '
                    : '';

                return $qty.($pe->provision?->description ?? $pe->provision?->name ?? 'Banderole');
            })->implode(', ');
            $info[] = $summary;

            $tracking = $client->bannerPickupMeta();

            if (! $client->needsBannerPickupInfo()) {
                $warning = 'déjà renseigné';
            } elseif ($this->isRelaunch && filled($tracking['relaunched_at'] ?? null)) {
                $date = Carbon::parse($tracking['relaunched_at'])->format('d.m');
                $warning = "déjà relancé le {$date}";
            } elseif (! $this->isRelaunch && filled($tracking['requested_at'] ?? null)) {
                $date = Carbon::parse($tracking['requested_at'])->format('d.m');
                $warning = "déjà demandé le {$date}";
            } elseif ($this->isRelaunch && blank($tracking['requested_at'] ?? null)) {
                $info[] = 'pas encore demandé';
            }
        }

        $description = $disabled
            ? 'Ignoré : '.$disabled
            : '→ '.$email.($info ? ' · '.implode(' · ', $info) : '').($warning ? ' · ⚠ '.$warning : '');

        return [
            'label'       => $client->name ?? 'Client #'.$client->getKey(),
            'client'      => $client,
            'email'       => $email,
            'disabled'    => $disabled,
            'warning'     => $warning,
            'checked'     => $disabled === null && $warning === null,
            'description' => $description,
        ];
    }

    protected function configureModalTexts(): void
    {
        $this->label('Demander infos banderoles')
            ->icon('heroicon-o-flag')
            ->color('info')
            ->modalHeading('Demander les informations de récupération des banderoles')
            ->modalDescription('Vérifiez la liste : seuls les destinataires cochés recevront l\'e-mail. Rien n\'est envoyé avant de valider.')
            ->modalSubmitActionLabel('Envoyer aux destinataires cochés');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureModalTexts();

        $this->requiresConfirmation(false)
            ->deselectRecordsAfterCompletion()
            ->schema(function (Collection $records): array {
                $clients = $this->resolveUniqueClients($records);
                $preview = ['options' => [], 'descriptions' => [], 'default' => [], 'disabled' => [], 'counts' => []];
                $counts = ['send' => 0, 'warning' => 0, 'ignored' => 0];

                foreach ($clients as $client) {
                    $id = (int) $client->getKey();
                    $assessment = $this->assessClient($client);

                    $preview['options'][$id] = $assessment['label'];
                    $preview['descriptions'][$id] = $assessment['description'];

                    if ($assessment['disabled']) {
                        $preview['disabled'][] = $id;
                        $counts['ignored']++;
                    } elseif ($assessment['warning']) {
                        $counts['warning']++;
                    } else {
                        $counts['send']++;
                    }

                    if ($assessment['checked']) {
                        $preview['default'][] = $id;
                    }
                }

                $view = BulkInvoicePreview::compact($preview, 15, 'ignorés');
                $list = $view['preview'];

                $components = [
                    Text::make($clients->count().' client(s) · '.$counts['send'].' à envoyer · '.$counts['warning'].' déjà demandé(s)/renseigné(s) (décoché(s)) · '.$counts['ignored'].' ignoré(s)')->weight('bold'),
                ];

                if ($list['options'] !== []) {
                    $components[] = CheckboxList::make('client_ids')
                        ->label('Destinataires à contacter')
                        ->options($list['options'])
                        ->descriptions($list['descriptions'])
                        ->default($list['default'])
                        ->disableOptionWhen(fn (string $value): bool => in_array((int) $value, $list['disabled'], true))
                        ->bulkToggleable()
                        ->searchable();
                }

                if ($view['summary']) {
                    $components[] = Text::make($view['summary'])->color('gray');
                }

                return $components;
            })
            ->action(function (Collection $records, array $data) {
                $clients = $this->resolveUniqueClients($records);
                $title = $this->isRelaunch
                    ? 'Relance récupération des banderoles'
                    : 'Demande récupération des banderoles';
                $report = new BulkMailReport($title);
                $selected = collect($data['client_ids'] ?? [])->map(fn ($id): int => (int) $id);

                foreach ($clients as $client) {
                    $id = (int) $client->getKey();
                    $assessment = $this->assessClient($client);

                    if (! $selected->contains($id)) {
                        $report->skipped($assessment['label'], 'non coché');

                        continue;
                    }

                    if ($assessment['disabled']) {
                        $report->skipped($assessment['label'], $assessment['disabled']);

                        continue;
                    }

                    try {
                        $notification = $this->isRelaunch
                            ? new ClientBannerPickupRelaunch
                            : new ClientBannerPickupRequest;

                        $client->notify($notification);
                        $client->recordBannerPickupTracking($this->isRelaunch ? 'relaunched_at' : 'requested_at');
                        $report->sent($assessment['label'], $assessment['email']);
                    } catch (Throwable $e) {
                        report($e);
                        $report->failed($assessment['label'], $e->getMessage());
                    }
                }

                $report->send();
            });
    }
}
