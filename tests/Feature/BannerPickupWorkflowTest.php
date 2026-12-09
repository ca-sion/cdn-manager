<?php

declare(strict_types=1);

use App\Models\Client;
use Livewire\Livewire;
use App\Models\Contact;
use App\Models\Edition;
use App\Models\Provision;
use App\Enums\ContactRoleEnum;
use App\Models\ProvisionElement;
use App\Livewire\FrontBannerPickup;
use Illuminate\Support\Facades\URL;
use App\Enums\BannerPickupStatusEnum;
use Illuminate\Support\Facades\Notification;
use App\Filament\Actions\SendBannerPickupAction;
use App\Notifications\ClientBannerPickupRequest;
use App\Notifications\ClientBannerPickupRelaunch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Filament\Actions\SendBannerPickupBulkAction;
use App\Filament\Actions\SendBannerPickupRelaunchBulkAction;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->edition = Edition::factory()->create([
        'name'     => 'Édition 2026',
        'year'     => '2026',
        'metadata' => [
            'banners_pickup_start_date' => '2026-12-04',
            'banners_pickup_end_date'   => '2026-12-10',
            'advertisers_email'         => 'pub@coursedenoel.ch',
            'advertisers_signature'     => 'Michael Ravedoni',
        ],
    ]);

    setting(['edition_id' => $this->edition->id]);
    session()->put('edition_id', $this->edition->id);

    $this->bannerProvision = Provision::factory()->create([
        'edition_id'  => $this->edition->id,
        'product_id'  => null,
        'name'        => 'Banderole',
        'description' => 'Banderole 3m',
    ]);
    $this->beachflagProvision = Provision::factory()->create([
        'edition_id'  => $this->edition->id,
        'product_id'  => null,
        'name'        => 'Beachflag',
        'description' => 'Beachflag',
    ]);
    $this->otherProvision = Provision::factory()->create([
        'edition_id'  => $this->edition->id,
        'product_id'  => null,
        'name'        => 'Annonce journal',
        'description' => 'Annonce journal 1/4 page',
    ]);

    setting([
        'reports_banners_provisions' => [
            $this->bannerProvision->id,
            $this->beachflagProvision->id,
        ],
    ]);
});

it('forbids access to front banner pickup without a valid signature', function () {
    $client = Client::factory()->create();

    $this->get(route('front.banner-pickup', $client))
        ->assertForbidden();
});

it('allows a client with valid signature to submit banner pickup info across all their banners without overwriting internal fields', function () {
    $client = Client::factory()->create([
        'name'     => 'Garage du Rhône SA',
        'address'  => 'Rue de la Gare 10',
        'locality' => 'Sion',
    ]);

    $pe1 = ProvisionElement::factory()->create([
        'edition_id'        => $this->edition->id,
        'provision_id'      => $this->bannerProvision->id,
        'recipient_type'    => Client::class,
        'recipient_id'      => $client->id,
        'numeric_indicator' => '2',
        'precision'         => 'Zone Arrivée',
        'responsible'       => 'Marc',
    ]);

    $pe2 = ProvisionElement::factory()->create([
        'edition_id'        => $this->edition->id,
        'provision_id'      => $this->beachflagProvision->id,
        'recipient_type'    => Client::class,
        'recipient_id'      => $client->id,
        'numeric_indicator' => '1',
        'precision'         => 'Zone Départ',
        'responsible'       => 'Luc',
    ]);

    $peOther = ProvisionElement::factory()->create([
        'edition_id'     => $this->edition->id,
        'provision_id'   => $this->otherProvision->id,
        'recipient_type' => Client::class,
        'recipient_id'   => $client->id,
    ]);

    $signedUrl = URL::signedRoute('front.banner-pickup', $client->id);
    $this->get($signedUrl)->assertOk();

    $days = Edition::currentBannersPickupWindow()['days'];

    // Samedi 5 déc. et dimanche 6 déc. doivent être exclus des jours à cocher
    expect($days)->not->toHaveKey('2026-12-05')
        ->not->toHaveKey('2026-12-06')
        ->toHaveKey('2026-12-04');

    $dayKeys = array_keys($days);

    Livewire::test(FrontBannerPickup::class, ['record' => $client])
        ->fillForm([
            'pickup_days'      => [$dayKeys[0], $dayKeys[2]],
            'pickup_hours'     => '08h30 - 12h00 et 13h30 - 17h00',
            'contact_location' => 'Réception bâtiment B',
            'contact_text'     => 'Jean Dupont · 079 123 45 67',
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertSet('submitted', true);

    $pe1->refresh();
    $pe2->refresh();
    $peOther->refresh();
    $client->refresh();

    expect($pe1->contact_location)->toBe('Réception bâtiment B')
        ->and($pe1->contact_text)->toBe('Jean Dupont · 079 123 45 67')
        ->and($pe1->pickup_availability)->toBe('Ve 04.12, Ma 08.12 · 08h30 - 12h00 et 13h30 - 17h00')
        ->and($pe1->precision)->toBe('Zone Arrivée')
        ->and($pe1->responsible)->toBe('Marc')
        ->and($pe2->contact_location)->toBe('Réception bâtiment B')
        ->and($pe2->precision)->toBe('Zone Départ')
        ->and($pe2->responsible)->toBe('Luc')
        ->and($peOther->contact_location)->toBeNull()
        ->and($client->bannerPickupStatus())->toBe(BannerPickupStatusEnum::Completed);
});

it('tracks banner pickup request, relaunch, and completion statuses and skips completed clients', function () {
    Notification::fake();

    $client = Client::factory()->create(['email' => 'partner@example.ch']);
    ProvisionElement::factory()->create([
        'edition_id'        => $this->edition->id,
        'provision_id'      => $this->bannerProvision->id,
        'recipient_type'    => Client::class,
        'recipient_id'      => $client->id,
        'numeric_indicator' => '2',
    ]);

    expect($client->bannerPickupStatus())->toBe(BannerPickupStatusEnum::NotRequested);

    $sent = SendBannerPickupAction::sendTo($client);
    expect($sent)->toBeTrue()
        ->and($client->fresh()->bannerPickupStatus())->toBe(BannerPickupStatusEnum::Requested);

    Notification::assertSentTo($client, ClientBannerPickupRequest::class, function (ClientBannerPickupRequest $notif) use ($client) {
        $mail = $notif->toMail($client);
        $rendered = $mail->render()->toHtml();

        return str_contains($mail->subject, 'Récupération des banderoles')
            && str_contains($rendered, '2× Banderole 3m')
            && str_contains($rendered, 'vendredi 4 décembre')
            && str_contains($rendered, 'jeudi 10 décembre')
            && str_contains($rendered, 'pub@coursedenoel.ch');
    });

    $relaunched = SendBannerPickupAction::sendTo($client->fresh(), new ClientBannerPickupRelaunch);
    expect($relaunched)->toBeTrue()
        ->and($client->fresh()->bannerPickupStatus())->toBe(BannerPickupStatusEnum::Relaunched);

    Notification::assertSentTo($client, ClientBannerPickupRelaunch::class);

    $client->fresh()->applyBannerPickupInfo([
        'contact_location'    => 'Dépôt',
        'contact_text'        => 'Paul',
        'pickup_availability' => 'Lundi 7 décembre · 09h00-12h00',
    ], fromClient: false);

    expect($client->fresh()->bannerPickupStatus())->toBe(BannerPickupStatusEnum::Completed)
        ->and(SendBannerPickupAction::sendTo($client->fresh()))->toBeFalse();
});

it('renders pickup availability in the banners pdf view', function () {
    $client = Client::factory()->create(['name' => 'Boulangerie Alpine']);
    $pe = ProvisionElement::factory()->create([
        'edition_id'       => $this->edition->id,
        'provision_id'     => $this->bannerProvision->id,
        'recipient_type'   => Client::class,
        'recipient_id'     => $client->id,
        'contact_location' => 'Magasin',
        'contact_text'     => 'Sophie · 079 000 00 00',
        'meta'             => ['pickup_availability' => 'Ma 08.12 · 08h00-12h00'],
    ]);

    $html = view('pdf.banners', [
        'provisions' => collect([$pe->load(['recipient', 'recipient.category', 'provision'])]),
        'edition'    => $this->edition,
    ])->render();

    expect($html)
        ->toContain('Magasin')
        ->toContain('Sophie · 079 000 00 00')
        ->toContain('Ma 08.12 · 08h00-12h00');
});

it('assesses clients properly in bulk send and relaunch selection modals', function () {
    $clientReady = Client::factory()->create(['name' => 'Prêt SA', 'email' => 'pret@example.ch']);
    ProvisionElement::factory()->create([
        'edition_id'        => $this->edition->id,
        'provision_id'      => $this->bannerProvision->id,
        'recipient_type'    => Client::class,
        'recipient_id'      => $clientReady->id,
        'numeric_indicator' => '1',
    ]);

    $clientRequested = Client::factory()->create(['name' => 'Déjà Demandé SA', 'email' => 'demande@example.ch']);
    ProvisionElement::factory()->create([
        'edition_id'     => $this->edition->id,
        'provision_id'   => $this->bannerProvision->id,
        'recipient_type' => Client::class,
        'recipient_id'   => $clientRequested->id,
    ]);
    $clientRequested->recordBannerPickupTracking('requested_at');

    $clientNoBanner = Client::factory()->create(['name' => 'Sans Banderole SA', 'email' => 'sans@example.ch']);

    $bulkSend = SendBannerPickupBulkAction::make();
    expect($bulkSend->assessClient($clientReady)['checked'])->toBeTrue()
        ->and($bulkSend->assessClient($clientRequested)['checked'])->toBeFalse()
        ->and($bulkSend->assessClient($clientRequested)['warning'])->toContain('déjà demandé')
        ->and($bulkSend->assessClient($clientNoBanner)['disabled'])->toBe('pas de banderole pour cette édition');

    $bulkRelaunch = SendBannerPickupRelaunchBulkAction::make();
    expect($bulkRelaunch->assessClient($clientRequested)['checked'])->toBeTrue()
        ->and($bulkRelaunch->assessClient($clientReady)['checked'])->toBeTrue();
});

it('resolves contact name and phone by role priority and falls back to client general phone in banners pdf', function () {
    $client = Client::factory()->create([
        'name'  => 'Entreprise Test SA',
        'phone' => '027 111 22 33',
    ]);

    $adminContact = Contact::factory()->create([
        'first_name' => 'Alice',
        'last_name'  => 'Admin',
        'phone'      => '079 111 11 11',
    ]);
    $execContact = Contact::factory()->create([
        'first_name' => 'Marc',
        'last_name'  => 'Directeur',
        'phone'      => '079 222 22 22',
    ]);
    $commercialContact = Contact::factory()->create([
        'first_name' => 'Luc',
        'last_name'  => 'Vente',
        'phone'      => '079 333 33 33',
    ]);

    $client->contacts()->attach($adminContact->id, ['type' => ContactRoleEnum::Administration->value, 'order_column' => 1]);
    $client->contacts()->attach($execContact->id, ['type' => ContactRoleEnum::Executive->value, 'order_column' => 2]);
    $client->contacts()->attach($commercialContact->id, ['type' => ContactRoleEnum::Commercial->value, 'order_column' => 3]);

    $pe = ProvisionElement::factory()->create([
        'edition_id'     => $this->edition->id,
        'provision_id'   => $this->bannerProvision->id,
        'recipient_type' => Client::class,
        'recipient_id'   => $client->id,
    ]);

    expect($pe->fresh()->recipientPhoneContactLabel())->toBe('Luc Vente · 079 333 33 33');

    // Without phone on commercial contact, falls back to executive with phone
    $commercialContact->update(['phone' => null]);
    expect($pe->fresh()->recipientPhoneContactLabel())->toBe('Marc Directeur · 079 222 22 22');

    // Without executive contact, falls back to administration with phone
    $client->contacts()->detach($execContact->id);
    expect($pe->fresh()->recipientPhoneContactLabel())->toBe('Alice Admin · 079 111 11 11');

    // Without phone on any role contact, keeps contact name + falls back to client general phone
    $adminContact->update(['phone' => null]);
    expect($pe->fresh()->recipientPhoneContactLabel())->toBe('Luc Vente · 027 111 22 33');

    // Without any contacts, falls back to client general phone only
    $client->contacts()->detach();
    expect($pe->fresh()->recipientPhoneContactLabel())->toBe('027 111 22 33');

    $html = view('pdf.banners', [
        'provisions' => collect([$pe->fresh()->load(['recipient', 'recipient.category', 'provision'])]),
        'edition'    => $this->edition,
    ])->render();

    expect($html)
        ->toContain('Entreprise Test SA')
        ->toContain('contact-micro')
        ->toContain('027 111 22 33');
});
