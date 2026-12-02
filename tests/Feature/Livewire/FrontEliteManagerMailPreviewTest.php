<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire;

use Tests\TestCase;
use Livewire\Livewire;
use App\Models\RunRegistration;
use App\Enums\RunRegistrationType;
use App\Livewire\FrontEliteManager;
use App\Models\RunRegistrationElement;
use App\Notifications\EliteRunnerFormLink;
use Illuminate\Support\Facades\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Notifications\EliteRunnerContractFinalized;

class FrontEliteManagerMailPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_open_mail_preview_loads_form_link_email_and_signed_url(): void
    {
        $registration = RunRegistration::create([
            'run_registration_type' => RunRegistrationType::Elite,
            'contact_email'         => 'julien@example.com',
        ]);

        $element = RunRegistrationElement::create([
            'run_registration_id' => $registration->id,
            'first_name'          => 'Julien',
            'last_name'           => 'Wanders',
            'email'               => 'julien@example.com',
        ]);

        Livewire::test(FrontEliteManager::class)
            ->call('openMailPreview', $element->id, 'form_link')
            ->assertSet('showMailPreviewModal', true)
            ->assertSet('previewRecipient', 'julien@example.com')
            ->assertSet('previewType', 'form_link')
            ->assertSee('Invitation fiche coureur')
            ->assertSee('Compléter ma fiche');
    }

    public function test_confirm_send_preview_mail_dispatches_notification_and_closes_modal(): void
    {
        Notification::fake();

        $registration = RunRegistration::create([
            'run_registration_type' => RunRegistrationType::Elite,
            'contact_email'         => 'fabienne@example.com',
        ]);

        $element = RunRegistrationElement::create([
            'run_registration_id' => $registration->id,
            'first_name'          => 'Fabienne',
            'last_name'           => 'Schlumpf',
            'email'               => 'fabienne@example.com',
        ]);

        Livewire::test(FrontEliteManager::class)
            ->call('openMailPreview', $element->id, 'form_link')
            ->call('confirmSendPreviewMail')
            ->assertSet('showMailPreviewModal', false);

        Notification::assertSentTo($registration, EliteRunnerFormLink::class);

        Livewire::test(FrontEliteManager::class)
            ->call('openMailPreview', $element->id, 'finalized_contract')
            ->call('confirmSendPreviewMail')
            ->assertSet('showMailPreviewModal', false);

        Notification::assertSentTo($registration, EliteRunnerContractFinalized::class);
    }
}
