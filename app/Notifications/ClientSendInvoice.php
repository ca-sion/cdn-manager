<?php

namespace App\Notifications;

use App\Models\Invoice;
use Illuminate\Bus\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;

class ClientSendInvoice extends Notification
{
    use Queueable;

    public $invoice;

    /**
     * Create a new notification instance.
     */
    public function __construct(Invoice $invoice)
    {
        $this->invoice = $invoice;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $editionYear = $this->invoice->edition?->year;
        $dueDate = Carbon::parse($this->invoice->due_date)->locale('fr_CH')->isoFormat('L');
        $isCourses = $this->invoice->type() === 'courses';

        $introLine = $isCourses
            ? 'Suite à votre inscription à la Course de Noël et Trail des Châteaux '.$editionYear.', nous vous adressons la présente facture (F'.$this->invoice->number.'). Pour la visionner, cliquez sur le bouton ci-après.'
            : 'Selon notre partenariat, nous vous adressons la présente facture pour le versement du montant convenu. Pour la visionner, cliquez sur le bouton ci-après.';

        $closingLine = $isCourses
            ? 'Nous vous remercions chaleureusement pour votre participation.'
            : 'Nous vous remercions chaleureusement pour votre généreux soutien.';

        return (new MailMessage)
            ->subject('Course de Noël et Trail des Châteaux '.$editionYear.' - Facture (F'.$this->invoice->number.')')
            ->replyTo('info@coursedenoel.ch')
            ->bcc('info@coursedenoel.ch')
            ->greeting('Bonjour,')
            ->line($introLine)
            ->action('Visionner la facture', $this->invoice->link)
            ->line('Vous pouvez la payer d\'ici au '.$dueDate.' en utilisant le bulletin de versement (QR-facture) figurant sur la facture.')
            ->line($closingLine)
            ->line(new HtmlString('Je reste à votre disposition pour toutes questions ou remarques.<br>Meilleures salutations'))
            ->salutation('Michael Ravedoni, Administration');
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            //
        ];
    }
}
