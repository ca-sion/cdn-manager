<?php

declare(strict_types=1);

use App\Models\User;
use App\Models\Client;
use App\Models\School;
use Livewire\Livewire;
use App\Models\Contact;
use App\Models\Edition;
use App\Models\Invoice;
use App\Models\Provision;
use App\Enums\ContactRoleEnum;
use App\Models\ClientCategory;
use App\Models\RunRegistration;
use App\Enums\InvoiceStatusEnum;
use App\Models\ProvisionElement;
use App\Services\InvoiceService;
use App\Enums\EngagementStageEnum;
use App\Enums\RunRegistrationType;
use App\Enums\EngagementStatusEnum;
use App\Services\ClientMergeService;
use App\Services\EngagementSnapshot;
use Illuminate\Support\Facades\View;
use App\Notifications\ClientSendInvoice;
use App\Enums\ProvisionElementStatusEnum;
use App\Filament\Resources\ClientResource;
use App\Services\ClientProvisioningService;
use App\Services\RegistrationTableReconciler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Filament\Actions\Support\BulkInvoicePreview;
use ElicDev\SiteProtection\Http\Middleware\SiteProtection;
use App\Filament\Resources\ClientResource\Pages\ListClients;
use App\Filament\Resources\RunRegistrationResource\Pages\ListRunRegistrations;
use App\Filament\Resources\ProvisionElementResource\Pages\ListProvisionElements;

uses(RefreshDatabase::class);

beforeEach(function () {
    Edition::firstOrCreate(['id' => 1], ['name' => '2026', 'year' => '2026']);
});

it('creates a client from a run registration using locality instead of city and attaches the contact', function () {
    $registration = RunRegistration::create([
        'run_registration_type'  => RunRegistrationType::Company,
        'company_name'           => 'Boulangerie Alpine SA',
        'invoicing_company_name' => 'Boulangerie Alpine SA',
        'invoicing_address'      => 'Rue du Grand-Pont 12',
        'invoicing_postal_code'  => '1950',
        'invoicing_locality'     => 'Sion',
        'invoicing_email'        => 'compta@alpine.ch',
        'contact_first_name'     => 'Jean',
        'contact_last_name'      => 'Dupont',
        'contact_email'          => 'jean@alpine.ch',
        'contact_phone'          => '027 123 45 67',
    ]);

    $service = app(ClientProvisioningService::class);
    $client = $service->createClientFromRegistration($registration);

    expect($client->name)->toBe('Boulangerie Alpine SA')
        ->and($client->locality)->toBe('Sion')
        ->and($client->postal_code)->toBe('1950')
        ->and($client->invoicing_email)->toBe('compta@alpine.ch')
        ->and($registration->fresh()->client_id)->toBe($client->id);

    $contact = $client->contacts()->first();
    expect($contact)->not->toBeNull()
        ->and($contact->email)->toBe('jean@alpine.ch')
        ->and($contact->pivot->type)->toBe(ContactRoleEnum::Administration->value);
});

it('detects exact and probable duplicate clients and groups bulk registrations', function () {
    $existing = Client::create([
        'name'            => 'École primaire de Champsec',
        'postal_code'     => '1950',
        'locality'        => 'Sion',
        'invoicing_email' => 'direction@champsec.ch',
    ]);

    $school = School::create([
        'name'        => 'École de Champsec',
        'postal_code' => '1950',
        'locality'    => 'Sion',
        'client_id'   => $existing->id,
    ]);

    $reg1 = RunRegistration::create([
        'run_registration_type' => RunRegistrationType::School,
        'school_id'             => $school->id,
        'school_name'           => 'École de Champsec',
        'contact_email'         => 'prof1@champsec.ch',
    ]);

    $reg2 = RunRegistration::create([
        'run_registration_type' => RunRegistrationType::School,
        'school_id'             => $school->id,
        'school_name'           => 'École de Champsec',
        'contact_email'         => 'prof2@champsec.ch',
    ]);

    $regNew = RunRegistration::create([
        'run_registration_type' => RunRegistrationType::Company,
        'company_name'          => 'Garage du Rhône Sàrl',
        'invoicing_postal_code' => '1950',
        'invoicing_locality'    => 'Sion',
        'invoicing_email'       => 'info@garagerhone.ch',
    ]);

    $service = app(ClientProvisioningService::class);
    $groups = array_values($service->groupRegistrations(RunRegistration::all()));

    expect($groups)->toHaveCount(2);

    $schoolGroup = collect($groups)->firstWhere('status', 'exact');
    $newGroup = collect($groups)->firstWhere('status', 'new');

    expect($schoolGroup)->not->toBeNull()
        ->and($schoolGroup['registrations'])->toHaveCount(2)
        ->and($schoolGroup['candidates']->first()['client']->id)->toBe($existing->id)
        ->and($newGroup)->not->toBeNull()
        ->and($newGroup['data']['name'])->toBe('Garage du Rhône Sàrl');
});

it('preserves existing contacts and invoicing_email when associating a new registration contact', function () {
    $client = Client::create([
        'name'            => 'Ville de Sion',
        'email'           => 'info@sion.ch',
        'invoicing_email' => 'factures@sion.ch',
    ]);

    $sponsorContact = Contact::create([
        'first_name' => 'Marc',
        'last_name'  => 'Sponsor',
        'email'      => 'marc@sion.ch',
    ]);
    $client->contacts()->attach($sponsorContact->id, ['type' => ContactRoleEnum::Commercial->value]);

    $registration = RunRegistration::create([
        'run_registration_type' => RunRegistrationType::Company,
        'company_name'          => 'Ville de Sion',
        'invoicing_email'       => 'autre-facture@sion.ch',
        'contact_first_name'    => 'Sophie',
        'contact_last_name'     => 'Sport',
        'contact_email'         => 'sophie.sport@sion.ch',
    ]);

    app(ClientProvisioningService::class)->associateRegistrationsToClient([$registration], $client);

    $client->refresh();
    expect($client->invoicing_email)->toBe('factures@sion.ch')
        ->and($client->contacts()->count())->toBe(2)
        ->and($client->contacts()->where('email', 'marc@sion.ch')->exists())->toBeTrue()
        ->and($client->contacts()->where('email', 'sophie.sport@sion.ch')->exists())->toBeTrue();
});

it('reassigns run registrations when merging duplicate clients', function () {
    $primary = Client::create(['name' => 'Client Principal']);
    $secondary = Client::create(['name' => 'Client Doublon']);

    $registration = RunRegistration::create([
        'run_registration_type' => RunRegistrationType::Company,
        'client_id'             => $secondary->id,
        'company_name'          => 'Client Doublon',
    ]);

    app(ClientMergeService::class)->merge(
        $primary,
        $secondary,
        ['note' => null, 'invoicing_note' => null],
        $primary,
        $secondary
    );

    expect($registration->fresh()->client_id)->toBe($primary->id)
        ->and($secondary->fresh()->trashed())->toBeTrue();
});

it('tailors invoice email copy for courses vs prestations without attaching pdf or amount', function () {
    $client = Client::create([
        'name'            => 'École Test',
        'invoicing_email' => 'ecole@test.ch',
    ]);

    $courseInvoice = Invoice::create([
        'client_id'  => $client->id,
        'edition_id' => 1,
        'number'     => '2026001',
        'date'       => now(),
        'due_date'   => now()->addDays(30),
        'status'     => InvoiceStatusEnum::Ready,
        'meta'       => ['source' => 'run_registrations'],
        'positions'  => [
            ['name' => 'Inscriptions', 'cost' => 120, 'run_registration_element_ids' => [1, 2]],
        ],
    ]);

    $prestationInvoice = Invoice::create([
        'client_id'  => $client->id,
        'edition_id' => 1,
        'number'     => '2026002',
        'date'       => now(),
        'due_date'   => now()->addDays(30),
        'status'     => InvoiceStatusEnum::Ready,
        'positions'  => [
            ['name' => 'Bâche', 'cost' => 500, 'provision_element_id' => 10],
        ],
    ]);

    $courseMail = (new ClientSendInvoice($courseInvoice))->toMail($client);
    $prestationMail = (new ClientSendInvoice($prestationInvoice))->toMail($client);

    $courseBody = implode(' ', $courseMail->introLines).' '.implode(' ', $courseMail->outroLines);
    $prestationBody = implode(' ', $prestationMail->introLines).' '.implode(' ', $prestationMail->outroLines);

    expect($courseMail->attachments)->toBeEmpty()
        ->and($courseBody)->toContain('Suite à votre inscription')
        ->and($courseBody)->not->toContain('partenariat')
        ->and($courseBody)->not->toContain('120')
        ->and($courseBody)->not->toContain('attaché')
        ->and($prestationMail->attachments)->toBeEmpty()
        ->and($prestationBody)->toContain('Selon notre partenariat')
        ->and($prestationBody)->not->toContain('500')
        ->and($prestationBody)->not->toContain('attaché');
});

it('captures engagement snapshot without failing when a client has no engagement for the current edition', function () {
    $client = Client::create(['name' => 'Ancien Client Sans Engagement 2026']);
    $client->clientEngagements()->delete();

    $snapshot = EngagementSnapshot::capture([$client->id]);

    expect($snapshot[$client->id])->toBe([
        'existed' => false,
        'stage'   => null,
        'status'  => null,
    ]);
});

it('replaces client invoicing_email only when explicitly requested during association', function () {
    $client = Client::create([
        'name'            => 'Entreprise Test',
        'invoicing_email' => 'ancien@entreprise.ch',
    ]);

    $registration = RunRegistration::create([
        'run_registration_type' => RunRegistrationType::Company,
        'company_name'          => 'Entreprise Test',
        'invoicing_email'       => 'nouveau@entreprise.ch',
        'contact_email'         => 'contact@entreprise.ch',
    ]);

    app(ClientProvisioningService::class)->associateRegistrationsToClient(
        [$registration],
        $client,
        syncContact: true,
        replaceInvoicingEmail: true,
    );

    expect($client->fresh()->invoicing_email)->toBe('nouveau@entreprise.ch');
});

it('mounts and executes provisionClients bulk action on ListRunRegistrations without error', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $existing = Client::create([
        'name'            => 'Club Existant SA',
        'invoicing_email' => 'old@club.ch',
        'postal_code'     => '1950',
        'locality'        => 'Sion',
    ]);

    $regExisting = RunRegistration::create([
        'run_registration_type'  => RunRegistrationType::Company,
        'company_name'           => 'Club Existant SA',
        'invoicing_company_name' => 'Club Existant SA',
        'invoicing_email'        => 'old@club.ch',
        'invoicing_locality'     => 'Sion',
        'invoicing_postal_code'  => '1950',
    ]);

    $regNew = RunRegistration::create([
        'run_registration_type'  => RunRegistrationType::Company,
        'company_name'           => 'Nouvelle Société SA',
        'invoicing_company_name' => 'Nouvelle Société Facturation SA',
        'invoicing_email'        => 'facture@nouvellesociete.ch',
        'invoicing_locality'     => 'Sion',
        'invoicing_postal_code'  => '1950',
    ]);

    Livewire::test(ListRunRegistrations::class)
        ->mountTableBulkAction('provisionClients', [$regExisting, $regNew])
        ->callMountedTableBulkAction();

    expect($regExisting->fresh()->client_id)->toBe($existing->id)
        ->and($regNew->fresh()->client_id)->not->toBeNull();
});

it('displays the target invoicing email column on ListRunRegistrations', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $client = Client::create([
        'name'            => 'Entreprise Affichage SA',
        'invoicing_email' => 'compta-reelle@affichage.ch',
    ]);

    RunRegistration::create([
        'run_registration_type' => RunRegistrationType::Company,
        'client_id'             => $client->id,
        'company_name'          => 'Entreprise Affichage SA',
        'invoicing_email'       => 'autre-saisie@affichage.ch',
    ]);

    Livewire::test(ListRunRegistrations::class)
        ->assertSee('compta-reelle@affichage.ch')
        ->assertSee('autre-saisie@affichage.ch (différent)')
        ->assertSee(ClientResource::getUrl('edit', ['record' => $client->id]));
});

it('keeps distinct services with the same email in separate groups and marks email-only match as probable', function () {
    Client::create([
        'name'            => 'EPASC - Martigny',
        'invoicing_email' => 'denis.terrapon@edu.vs.ch',
        'postal_code'     => '1920',
        'locality'        => 'Martigny',
    ]);

    $regChateauneuf = RunRegistration::create([
        'run_registration_type'  => RunRegistrationType::School,
        'school_name'            => 'EPASC - Châteauneuf',
        'invoicing_company_name' => 'EPASC - Châteauneuf',
        'invoicing_email'        => 'denis.terrapon@edu.vs.ch',
        'invoicing_postal_code'  => '1950',
    ]);

    $regScai = RunRegistration::create([
        'run_registration_type'  => RunRegistrationType::School,
        'school_name'            => 'EPASC - SCAI',
        'invoicing_company_name' => 'EPASC - SCAI',
        'invoicing_email'        => 'denis.terrapon@edu.vs.ch',
        'invoicing_postal_code'  => '1920',
    ]);

    $service = app(ClientProvisioningService::class);
    $groups = array_values($service->groupRegistrations(collect([$regChateauneuf, $regScai])));

    expect($groups)->toHaveCount(2)
        ->and($groups[0]['status'])->toBe('probable')
        ->and($groups[0]['candidates']->first()['reason'])->toContain('nom différent')
        ->and($groups[1]['status'])->toBe('probable');
});

it('parses multi-rate and comment continuation rows in RegistrationTableReconciler and syncs client data', function () {
    $tsv = implode("\n", [
        "Entreprise\tAdresse\tAdresse suppl.\tNPA\tVille\tMail facturation\tCommentaire facture\tNombre de personnes\tPrix unitaire\tTotal",
        "EPASC - Martigny\tRue de Grimisuat 8\t\t1920\tMartigny\tdenis.terrapon@edu.vs.ch\t\t5\t25\t325",
        "\t\t\t\t\t\t\t5\t40\t",
        "Ministère public du Canton du Valais\tRue des Vergers 9\tCase postale 2305\t1950\tSion\tmp-sg@mp-sta.vs.ch\t\t27\t\t945",
        "\t\t\t\t\t\tbons vin chaud\t27\t\t945",
    ]);

    $reconciler = app(RegistrationTableReconciler::class);
    $rows = $reconciler->parseTsv($tsv);

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['name'])->toBe('EPASC - Martigny')
        ->and($rows[0]['count'])->toBe(10)
        ->and($rows[0]['total'])->toBe(325.0)
        ->and($rows[1]['name'])->toBe('Ministère public du Canton du Valais')
        ->and($rows[1]['address_extension'])->toBe('Case postale 2305')
        ->and($rows[1]['comment'])->toBe('bons vin chaud')
        ->and($rows[1]['count'])->toBe(27)
        ->and($rows[1]['total'])->toBe(945.0);

    $reg = RunRegistration::create([
        'run_registration_type'  => RunRegistrationType::Company,
        'company_name'           => 'Ministère public du Canton du Valais',
        'invoicing_company_name' => 'Ministère public du Canton du Valais',
    ]);

    $results = $reconciler->reconcile($rows);
    $mpResult = collect($results)->firstWhere('row.name', 'Ministère public du Canton du Valais');

    expect($mpResult['registration']->id)->toBe($reg->id)
        ->and($mpResult['diffs'])->toContain('Client manquant');

    $client = $reconciler->applyRowSync($mpResult['row'], $mpResult['registration'], $mpResult['client']);

    expect($client->invoicing_address_extension)->toBe('Case postale 2305')
        ->and($client->invoicing_email)->toBe('mp-sg@mp-sta.vs.ch')
        ->and($client->invoicing_note)->toBe('bons vin chaud')
        ->and($reg->fresh()->client_id)->toBe($client->id);
});

it('shows provision details and missing email/product warnings in BulkInvoicePreview::provisions', function () {
    $provisionWithProduct = Provision::factory()->create([
        'name'       => 'Bâche Terrain',
        'product_id' => null,
        'edition_id' => 1,
    ]);
    $provisionWithoutProduct = Provision::factory()->create([
        'name'       => 'Prestation sans produit',
        'product_id' => null,
        'edition_id' => 1,
    ]);

    $client = Client::create([
        'name'            => 'Sponsor Sans Email',
        'email'           => null,
        'invoicing_email' => null,
    ]);

    ProvisionElement::factory()->create([
        'recipient_type' => Client::class,
        'recipient_id'   => $client->id,
        'provision_id'   => $provisionWithProduct->id,
        'edition_id'     => 1,
        'has_product'    => true,
        'quantity'       => 1,
        'cost'           => 500,
        'tax_rate'       => 8.1,
    ]);

    ProvisionElement::factory()->create([
        'recipient_type' => Client::class,
        'recipient_id'   => $client->id,
        'provision_id'   => $provisionWithoutProduct->id,
        'edition_id'     => 1,
        'has_product'    => false,
    ]);

    $preview = BulkInvoicePreview::provisions([$client->id]);
    $description = $preview['descriptions'][$client->id];

    expect($description)->toContain('Bâche Terrain')
        ->and($description)->toContain('1 sans produit')
        ->and($description)->toContain('pas d\'e-mail de facturation');
});

it('filters ProvisionElements by client category and renders Client to_invoice_summary', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $catSponsor = ClientCategory::create(['name' => 'Sponsors']);
    $catOther = ClientCategory::create(['name' => 'Autres']);

    $sponsor = Client::create(['name' => 'Sponsor Cat', 'category_id' => $catSponsor->id]);
    $other = Client::create(['name' => 'Autre Cat', 'category_id' => $catOther->id]);

    $provision = Provision::factory()->create(['name' => 'Annonce Programme', 'product_id' => null, 'edition_id' => 1]);

    $peSponsor = ProvisionElement::factory()->create([
        'recipient_type' => Client::class,
        'recipient_id'   => $sponsor->id,
        'provision_id'   => $provision->id,
        'edition_id'     => 1,
        'has_product'    => true,
        'quantity'       => 1,
        'cost'           => 300,
    ]);
    $peOther = ProvisionElement::factory()->create([
        'recipient_type' => Client::class,
        'recipient_id'   => $other->id,
        'provision_id'   => $provision->id,
        'edition_id'     => 1,
        'has_product'    => true,
        'quantity'       => 1,
        'cost'           => 200,
    ]);

    Livewire::test(ListProvisionElements::class)
        ->filterTable('client_category', [$catSponsor->id])
        ->assertCanSeeTableRecords([$peSponsor])
        ->assertCanNotSeeTableRecords([$peOther]);

    Livewire::test(ListClients::class)
        ->assertCanSeeTableRecords([$sponsor, $other]);
});

it('unchecks lost, cancelled and action_required clients by default in BulkInvoicePreview', function () {
    $provision = Provision::factory()->create(['name' => 'Stand', 'product_id' => null, 'edition_id' => 1]);

    $makeClient = function (string $name, EngagementStageEnum $stage, ?EngagementStatusEnum $status = null) use ($provision) {
        $c = Client::create(['name' => $name, 'invoicing_email' => 'ok@test.ch']);
        ProvisionElement::factory()->create([
            'recipient_type' => Client::class,
            'recipient_id'   => $c->id,
            'provision_id'   => $provision->id,
            'edition_id'     => 1,
            'has_product'    => true,
            'quantity'       => 1,
            'cost'           => 100,
        ]);
        $c->currentEngagement()->update([
            'stage'  => $stage->value,
            'status' => $status?->value,
        ]);

        return $c;
    };

    $ok = $makeClient('Client OK', EngagementStageEnum::Confirmed);
    $lost = $makeClient('Client Perdu', EngagementStageEnum::Lost);
    $cancelled = $makeClient('Client Annulé', EngagementStageEnum::Confirmed, EngagementStatusEnum::Cancelled);
    $actionReq = $makeClient('Client Action Requise', EngagementStageEnum::Confirmed, EngagementStatusEnum::ActionRequired);

    $preview = BulkInvoicePreview::provisions([$ok->id, $lost->id, $cancelled->id, $actionReq->id]);

    expect($preview['default'])->toBe([$ok->id, $actionReq->id])
        ->and($preview['disabled'])->toBeEmpty()
        ->and($preview['descriptions'][$lost->id])->toContain('Perdu')
        ->and($preview['descriptions'][$cancelled->id])->toContain('Annulé')
        ->and($preview['descriptions'][$actionReq->id])->toContain('Action requise');
});

it('excludes cancelled and suspended provision elements from invoicing', function () {
    $provision = Provision::factory()->create(['name' => 'Bâche', 'product_id' => null, 'edition_id' => 1]);
    $client = Client::create(['name' => 'Client Prestations Mixtes', 'invoicing_email' => 'ok@test.ch']);

    $confirmed = ProvisionElement::factory()->create([
        'recipient_type' => Client::class,
        'recipient_id'   => $client->id,
        'provision_id'   => $provision->id,
        'edition_id'     => 1,
        'status'         => ProvisionElementStatusEnum::Confirmed,
        'has_product'    => true,
        'quantity'       => 1,
        'cost'           => 400,
    ]);

    ProvisionElement::factory()->create([
        'recipient_type' => Client::class,
        'recipient_id'   => $client->id,
        'provision_id'   => $provision->id,
        'edition_id'     => 1,
        'status'         => ProvisionElementStatusEnum::Cancelled,
        'has_product'    => true,
        'quantity'       => 1,
        'cost'           => 250,
    ]);

    ProvisionElement::factory()->create([
        'recipient_type' => Client::class,
        'recipient_id'   => $client->id,
        'provision_id'   => $provision->id,
        'edition_id'     => 1,
        'status'         => ProvisionElementStatusEnum::Suspended,
        'has_product'    => true,
        'quantity'       => 1,
        'cost'           => 150,
    ]);

    $preview = InvoiceService::previewInvoiceByClient($client->id);
    $overview = InvoiceService::billingOverview($client->id);

    expect($preview['count'])->toBe(1)
        ->and($preview['amount'])->toBe(400.0)
        ->and($overview['to_invoice']->pluck('id')->all())->toBe([$confirmed->id])
        ->and($overview['without_product'])->toBe(0);
});

it('filters ListClients by to_invoice and provision_in without session edition_id', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $provision = Provision::factory()->create(['name' => 'Bâche Spéciale', 'product_id' => null, 'edition_id' => 1]);
    $billable = Client::create(['name' => 'Client Facturable']);
    $empty = Client::create(['name' => 'Client Vide']);

    ProvisionElement::factory()->create([
        'recipient_type' => Client::class,
        'recipient_id'   => $billable->id,
        'provision_id'   => $provision->id,
        'edition_id'     => 1,
        'status'         => ProvisionElementStatusEnum::Confirmed,
        'has_product'    => true,
        'quantity'       => 1,
        'cost'           => 350,
    ]);

    Livewire::test(ListClients::class)
        ->filterTable('to_invoice')
        ->assertCanSeeTableRecords([$billable])
        ->assertCanNotSeeTableRecords([$empty])
        ->resetTableFilters()
        ->filterTable('provision_in', [$provision->id])
        ->assertCanSeeTableRecords([$billable])
        ->assertCanNotSeeTableRecords([$empty]);
});

it('renders client invoices column once per client even with multiple invoices', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $client = Client::create(['name' => 'Client Multi Factures']);
    Invoice::create([
        'client_id'  => $client->id,
        'edition_id' => 1,
        'number'     => '2026881',
        'date'       => now(),
        'due_date'   => now()->addDays(30),
        'status'     => InvoiceStatusEnum::Paid,
    ]);
    Invoice::create([
        'client_id'  => $client->id,
        'edition_id' => 1,
        'number'     => '2026882',
        'date'       => now(),
        'due_date'   => now()->addDays(30),
        'status'     => InvoiceStatusEnum::Sent,
    ]);

    $component = Livewire::test(ListClients::class);
    $html = $component->html();

    expect(substr_count($html, 'Éditer la facture 2026881'))->toBe(1)
        ->and(substr_count($html, 'Éditer la facture 2026882'))->toBe(1);
});

it('groups legacy "(x participant(s))" invoice lines together in financialReport', function () {
    $this->withoutMiddleware([SiteProtection::class]);
    $user = User::factory()->create();
    $this->actingAs($user);

    $client = Client::create(['name' => 'Client Rapport']);
    Invoice::create([
        'client_id'  => $client->id,
        'edition_id' => 1,
        'number'     => '2026901',
        'date'       => now(),
        'due_date'   => now()->addDays(30),
        'status'     => InvoiceStatusEnum::Sent,
        'positions'  => [
            ['name' => 'Course Dames (1 participant)', 'quantity' => 1, 'cost' => 40, 'tax_rate' => 0],
            ['name' => 'Course Dames (3 participants)', 'quantity' => 3, 'cost' => 40, 'tax_rate' => 0],
            ['name' => 'Course Hommes (moins de 4:30) (2 participants)', 'quantity' => 2, 'cost' => 40, 'tax_rate' => 0],
        ],
    ]);

    $capturedProducts = null;
    View::composer('pdf.financial-report', function ($view) use (&$capturedProducts) {
        $capturedProducts = $view->getData()['invoicedByProduct'];
    });

    $response = $this->get(route('reports.financial', ['edition' => '2026']));

    $response->assertStatus(200);

    expect($capturedProducts)->not->toBeNull()
        ->and($capturedProducts->keys()->all())->toBe(['Course Dames', 'Course Hommes (moins de 4:30)'])
        ->and($capturedProducts->get('Course Dames')['quantity'])->toBe(4)
        ->and($capturedProducts->get('Course Dames')['total'])->toBe(160.0)
        ->and($capturedProducts->get('Course Hommes (moins de 4:30)')['quantity'])->toBe(2);
});
