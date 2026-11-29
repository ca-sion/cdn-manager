<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Client;
use App\Models\Edition;
use Illuminate\Bus\Queueable;
use App\Models\ProvisionElement;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;

class ClientBannerPickupRequest extends Notification
{
    use Queueable;

    public function __construct(protected bool $isRelaunch = false) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Construit le résumé des banderoles/beachflags du client pour l'édition courante.
     */
    protected function resolveBannerSummary(Client $client): ?string
    {
        $elements = $client->currentBannerProvisionElements();

        if ($elements->isEmpty()) {
            return null;
        }

        return $elements
            ->map(function (ProvisionElement $pe): string {
                $qty = ($pe->numeric_indicator !== null && $pe->numeric_indicator !== '')
                    ? $pe->numeric_indicator.'× '
                    : '';
                $label = $pe->provision?->description ?? $pe->provision?->name ?? 'Banderole';

                return '- '.$qty.$label;
            })
            ->implode("\n");
    }

    public function toMail(object $notifiable): MailMessage
    {
        if (! $notifiable instanceof Client) {
            return (new MailMessage)->subject('')->line('');
        }

        $summary = $this->resolveBannerSummary($notifiable);

        if ($summary === null) {
            return (new MailMessage)->subject('')->line('');
        }

        $year = Edition::currentYear();
        $window = Edition::currentBannersPickupWindow();
        $email = Edition::currentMeta('advertisers_email');
        $signature = Edition::currentMeta('advertisers_signature');

        $subjectPrefix = $this->isRelaunch ? 'Rappel - ' : '';
        $intro = $this->isRelaunch
            ? 'Sauf erreur de notre part, nous n\'avons pas encore reçu vos disponibilités pour la récupération du matériel publicitaire à placer sur le parcours de la Course de Noël et du Trail des Châteaux.'
            : 'La Course de Noël arrive tout bientôt. Je vous contacte à propos de la récupération du matériel publicitaire à placer sur le parcours.';

        return (new MailMessage)
            ->subject('🏃‍♂️ Course de Noël et Trail des Châteaux '.$year.' - '.$subjectPrefix.'Récupération des banderoles ('.$notifiable->name.')')
            ->replyTo($email)
            ->bcc($email)
            ->greeting('Bonjour,')
            ->line($intro)
            ->line('Selon le contrat de partenariat qui nous unit, vous avez à nous remettre :')
            ->line([$summary])
            ->line('Nous allons procéder à la récupération de ce matériel publicitaire **'.$window['label'].'**.')
            ->line('Pour nous faciliter le passage, merci de nous indiquer en quelques clics vos jours et horaires d\'ouverture, le lieu exact sur place ainsi qu\'une personne de contact :')
            ->action('Indiquer le lieu et les disponibilités', $notifiable->bannerPickupLink)
            ->line('Vous pouvez également simplement répondre à cet e-mail à l\'adresse ['.$email.'](mailto:'.$email.').')
            ->line('Merci pour votre soutien et belle journée !')
            ->salutation($signature);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [];
    }
}
