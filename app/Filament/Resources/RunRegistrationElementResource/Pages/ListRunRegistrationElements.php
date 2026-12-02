<?php

declare(strict_types=1);

namespace App\Filament\Resources\RunRegistrationElementResource\Pages;

use Filament\Actions\ImportAction;
use Filament\Resources\Pages\ListRecords;
use App\Filament\Imports\EliteRunnerImporter;
use App\Filament\Resources\RunRegistrationElementResource;

class ListRunRegistrationElements extends ListRecords
{
    protected static string $resource = RunRegistrationElementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ImportAction::make()
                ->label('Importer des élites (CSV)')
                ->importer(EliteRunnerImporter::class),
        ];
    }
}
