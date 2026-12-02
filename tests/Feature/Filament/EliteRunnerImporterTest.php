<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use Tests\TestCase;
use App\Models\User;
use Livewire\Livewire;
use App\Models\Edition;
use Filament\Facades\Filament;
use App\Models\RunRegistration;
use App\Enums\RunRegistrationType;
use App\Models\RunRegistrationElement;
use Filament\Actions\Imports\Models\Import;
use App\Filament\Imports\EliteRunnerImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Filament\Resources\RunRegistrationElementResource\Pages\ListRunRegistrationElements;

class EliteRunnerImporterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $edition = Edition::create(['year' => 2025, 'name' => '2025 Edition']);
        session(['edition_id' => $edition->id]);
        config(['cdn.default_edition_id' => $edition->id]);

        $this->actingAs(User::factory()->create());
        Filament::setCurrentPanel('admin');
    }

    public function test_list_run_registration_elements_has_import_header_action(): void
    {
        Livewire::test(ListRunRegistrationElements::class)
            ->assertActionExists('import');
    }

    public function test_resolve_record_creates_elite_registration_for_new_runner(): void
    {
        $import = new Import;
        $importer = new EliteRunnerImporter(
            import: $import,
            columnMap: [],
            options: [],
        );

        $reflection = new \ReflectionProperty($importer, 'data');
        $reflection->setValue($importer, [
            'first_name' => 'Julien',
            'last_name'  => 'Wanders',
        ]);

        $element = $importer->resolveRecord();

        $this->assertInstanceOf(RunRegistrationElement::class, $element);
        $this->assertFalse($element->exists);
        $this->assertNotNull($element->run_registration_id);

        $registration = RunRegistration::find($element->run_registration_id);
        $this->assertNotNull($registration);
        $this->assertSame(RunRegistrationType::Elite, $registration->run_registration_type);
    }

    public function test_resolve_record_updates_existing_elite_runner_case_insensitively(): void
    {
        $registration = RunRegistration::create([
            'run_registration_type' => RunRegistrationType::Elite,
        ]);

        $existing = RunRegistrationElement::create([
            'run_registration_id' => $registration->id,
            'first_name'          => 'Julien',
            'last_name'           => 'Wanders',
        ]);

        $importer = new EliteRunnerImporter(
            import: new Import,
            columnMap: [],
            options: [],
        );

        $reflection = new \ReflectionProperty($importer, 'data');
        $reflection->setValue($importer, [
            'first_name' => '  julien ',
            'last_name'  => ' WANDERS ',
        ]);

        $resolved = $importer->resolveRecord();

        $this->assertTrue($resolved->exists);
        $this->assertSame($existing->id, $resolved->id);
        $this->assertSame(1, RunRegistration::where('run_registration_type', RunRegistrationType::Elite->value)->count());
    }

    public function test_resolve_record_does_not_match_non_elite_runner(): void
    {
        $companyRegistration = RunRegistration::create([
            'run_registration_type' => RunRegistrationType::Company,
        ]);

        RunRegistrationElement::create([
            'run_registration_id' => $companyRegistration->id,
            'first_name'          => 'Julien',
            'last_name'           => 'Wanders',
        ]);

        $importer = new EliteRunnerImporter(
            import: new Import,
            columnMap: [],
            options: [],
        );

        $reflection = new \ReflectionProperty($importer, 'data');
        $reflection->setValue($importer, [
            'first_name' => 'Julien',
            'last_name'  => 'Wanders',
        ]);

        $resolved = $importer->resolveRecord();

        $this->assertFalse($resolved->exists);
        $this->assertNotSame($companyRegistration->id, $resolved->run_registration_id);
        $this->assertSame(1, RunRegistration::where('run_registration_type', RunRegistrationType::Elite->value)->count());
    }

    public function test_completed_notification_body_formats_counts(): void
    {
        $import = new Import;
        $import->total_rows = 5;
        $import->successful_rows = 5;

        $body = EliteRunnerImporter::getCompletedNotificationBody($import);

        $this->assertSame('5 coureur(s) élite importé(s) ou mis à jour.', $body);
    }
}
