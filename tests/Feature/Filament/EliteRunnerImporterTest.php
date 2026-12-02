<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Models\Run;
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

    public function test_columns_have_french_labels(): void
    {
        $columns = collect(EliteRunnerImporter::getColumns())->keyBy(fn ($col) => $col->getName());

        $this->assertSame('Prénom', $columns->get('first_name')->getLabel());
        $this->assertSame('Nom', $columns->get('last_name')->getLabel());
        $this->assertSame('Dossard offert', $columns->get('has_free_registration_fee')->getLabel());
        $this->assertSame('Course (nom ou ID)', $columns->get('run_id')->getLabel());
    }

    public function test_country_normalization_handles_codes_and_names(): void
    {
        $this->assertSame('SUI', EliteRunnerImporter::normalizeCountryCode('SUI'));
        $this->assertSame('SUI', EliteRunnerImporter::normalizeCountryCode('CH'));
        $this->assertSame('SUI', EliteRunnerImporter::normalizeCountryCode('Suisse'));
        $this->assertSame('SUI', EliteRunnerImporter::normalizeCountryCode('Svizzera'));
        $this->assertSame('FRA', EliteRunnerImporter::normalizeCountryCode('fr'));
        $this->assertSame('BEL', EliteRunnerImporter::normalizeCountryCode('Belgique'));
        $this->assertSame('KEN', EliteRunnerImporter::normalizeCountryCode('Kenya'));
        $this->assertNull(EliteRunnerImporter::normalizeCountryCode('  '));
    }

    public function test_boolean_casting_handles_french_and_standard_values(): void
    {
        $this->assertTrue(EliteRunnerImporter::castBoolean('oui'));
        $this->assertTrue(EliteRunnerImporter::castBoolean('OUI'));
        $this->assertTrue(EliteRunnerImporter::castBoolean('o'));
        $this->assertTrue(EliteRunnerImporter::castBoolean('1'));
        $this->assertTrue(EliteRunnerImporter::castBoolean('yes'));
        $this->assertTrue(EliteRunnerImporter::castBoolean('x'));

        $this->assertFalse(EliteRunnerImporter::castBoolean('non'));
        $this->assertFalse(EliteRunnerImporter::castBoolean('0'));
        $this->assertFalse(EliteRunnerImporter::castBoolean(''));
        $this->assertFalse(EliteRunnerImporter::castBoolean(null));
    }

    public function test_resolve_run_id_and_gender_fallback_on_before_save(): void
    {
        $runMen = Run::create([
            'name'                => 'Élite Hommes',
            'gender'              => 'M',
            'available_for_types' => [RunRegistrationType::Elite->value],
        ]);

        $runWomen = Run::create([
            'name'                => 'Élite Femmes',
            'gender'              => 'F',
            'available_for_types' => [RunRegistrationType::Elite->value],
        ]);

        $this->assertSame($runMen->id, EliteRunnerImporter::resolveRunId((string) $runMen->id));
        $this->assertSame($runWomen->id, EliteRunnerImporter::resolveRunId('élite femmes'));
        $this->assertNull(EliteRunnerImporter::resolveRunId(''));

        $registration = RunRegistration::create([
            'run_registration_type' => RunRegistrationType::Elite,
        ]);

        $element = new RunRegistrationElement([
            'run_registration_id' => $registration->id,
            'first_name'          => 'Fabienne',
            'last_name'           => 'Schlumpf',
            'gender'              => 'F',
        ]);

        $importer = new EliteRunnerImporter(
            import: new Import,
            columnMap: [],
            options: [],
        );

        $recordProp = new \ReflectionProperty($importer, 'record');
        $recordProp->setValue($importer, $element);

        $beforeSave = new \ReflectionMethod($importer, 'beforeSave');
        $beforeSave->invoke($importer);

        $this->assertSame($runWomen->id, $element->run_id);
        $this->assertSame('Élite Femmes', $element->run_name);
    }

    public function test_email_normalization_keeps_first_address_when_multiple_present(): void
    {
        $this->assertSame(
            'zoe.abramowski@me.com',
            EliteRunnerImporter::normalizeEmail('zoe.abramowski@me.com; zoe.abramowski@icloud.com')
        );
        $this->assertSame('single@example.com', EliteRunnerImporter::normalizeEmail('  single@example.com  '));
        $this->assertNull(EliteRunnerImporter::normalizeEmail('  '));
    }
}
