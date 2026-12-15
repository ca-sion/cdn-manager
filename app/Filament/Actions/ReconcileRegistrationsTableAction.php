<?php

declare(strict_types=1);

namespace App\Filament\Actions;

use Throwable;
use Filament\Actions\Action;
use Filament\Schemas\Components\Text;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Forms\Components\CheckboxList;
use App\Services\RegistrationTableReconciler;
use Filament\Schemas\Components\Utilities\Get;

/**
 * Action d'en-tête permettant de coller le tableau Excel/TSV des inscriptions
 * pour contrôler les clients, e-mails, adresses, nombres de participants et montants.
 */
class ReconcileRegistrationsTableAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'reconcileTable';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Contrôler tableau Excel')
            ->icon('heroicon-o-table-cells')
            ->modalHeading('Contrôler et synchroniser depuis le tableau Excel')
            ->modalDescription('Collez les lignes copiées depuis Excel (avec ou sans en-tête) puis cliquez en dehors du champ pour comparer avec la base.')
            ->modalWidth('5xl')
            ->modalSubmitActionLabel('Appliquer les synchronisations cochées')
            ->schema([
                Textarea::make('tsv')
                    ->label('Tableau copié depuis Excel (TSV)')
                    ->rows(6)
                    ->placeholder("Entreprise\tAdresse\tAdresse suppl.\tNPA\tVille\tMail facturation\tCommentaire facture\tNombre de personnes\tPrix unitaire\tTotal")
                    ->live(onBlur: true)
                    ->required(),

                Text::make(function (Get $get): string {
                    $raw = (string) ($get('tsv') ?? '');
                    if (trim($raw) === '') {
                        return 'En attente de collage…';
                    }

                    $reconciler = app(RegistrationTableReconciler::class);
                    $rows = $reconciler->parseTsv($raw);
                    $results = $reconciler->reconcile($rows);

                    $ok = collect($results)->where('status', 'ok')->count();
                    $syncable = collect($results)->where('status', 'syncable')->count();
                    $warning = collect($results)->where('status', 'warning')->count();

                    return count($results)." ligne(s) analysée(s) · {$ok} OK · {$syncable} à synchroniser · {$warning} écart(s) à vérifier";
                })->weight('bold'),

                CheckboxList::make('sync_indexes')
                    ->label('Lignes à synchroniser (crée/associe le client et met à jour e-mail, adresse et note de facturation)')
                    ->options(function (Get $get): array {
                        $raw = (string) ($get('tsv') ?? '');
                        if (trim($raw) === '') {
                            return [];
                        }

                        $reconciler = app(RegistrationTableReconciler::class);
                        $results = $reconciler->reconcile($reconciler->parseTsv($raw));
                        $options = [];

                        foreach ($results as $res) {
                            $badge = match ($res['status']) {
                                'ok'       => '[OK]',
                                'syncable' => '[À sync]',
                                default    => '[ÉCART]',
                            };
                            $clientLabel = $res['client'] ? " → Client : {$res['client']->name}" : ' → Nouveau client';
                            $options[(string) $res['index']] = "{$badge} {$res['row']['name']}{$clientLabel}";
                        }

                        return $options;
                    })
                    ->descriptions(function (Get $get): array {
                        $raw = (string) ($get('tsv') ?? '');
                        if (trim($raw) === '') {
                            return [];
                        }

                        $reconciler = app(RegistrationTableReconciler::class);
                        $results = $reconciler->reconcile($reconciler->parseTsv($raw));
                        $descriptions = [];

                        foreach ($results as $res) {
                            $descriptions[(string) $res['index']] = $res['diffs'] !== []
                                ? implode(' · ', $res['diffs'])
                                : 'Tout correspond (client, e-mail, participants et montant)';
                        }

                        return $descriptions;
                    })
                    ->bulkToggleable()
                    ->visible(fn (Get $get): bool => trim((string) ($get('tsv') ?? '')) !== ''),
            ])
            ->action(function (array $data): void {
                $raw = (string) ($data['tsv'] ?? '');
                $selected = collect($data['sync_indexes'] ?? [])->map(fn ($i) => (int) $i)->all();

                if (trim($raw) === '' || $selected === []) {
                    Notification::make()
                        ->title('Aucune ligne cochée')
                        ->body('Analyse terminée, aucune modification appliquée.')
                        ->warning()
                        ->send();

                    return;
                }

                $reconciler = app(RegistrationTableReconciler::class);
                $results = $reconciler->reconcile($reconciler->parseTsv($raw));

                $synced = 0;
                $errors = [];

                foreach ($results as $res) {
                    if (! in_array($res['index'], $selected, true)) {
                        continue;
                    }

                    try {
                        $reconciler->applyRowSync($res['row'], $res['registration'], $res['client']);
                        $synced++;
                    } catch (Throwable $e) {
                        report($e);
                        $errors[] = $res['row']['name'].' : '.$e->getMessage();
                    }
                }

                if ($errors !== []) {
                    Notification::make()
                        ->title("{$synced} ligne(s) synchronisée(s), avec erreurs")
                        ->body(implode("\n", $errors))
                        ->warning()
                        ->persistent()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title("{$synced} ligne(s) synchronisée(s) avec succès")
                    ->success()
                    ->send();
            });
    }
}
