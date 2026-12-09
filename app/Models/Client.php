<?php

namespace App\Models;

use App\Helpers\AppHelper;
use Illuminate\Support\Arr;
use App\Enums\ContactRoleEnum;
use App\Observers\ClientObserver;
use Spatie\MediaLibrary\HasMedia;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;
use App\Enums\BannerPickupStatusEnum;
use Illuminate\Database\Eloquent\Model;
use App\Notifications\ClientSendInvoice;
use Illuminate\Notifications\Notifiable;
use App\Notifications\VipResponseUpdated;
use Illuminate\Notifications\Notification;
use Spatie\MediaLibrary\InteractsWithMedia;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Notifications\RecipientSendVipInvitation;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[ObservedBy([ClientObserver::class])]
class Client extends Model implements HasMedia
{
    use HasFactory;
    use InteractsWithMedia;
    use Notifiable;
    use SoftDeletes;

    /**
     * The attributes that aren't mass assignable.
     *
     * @var array
     */
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
        ];
    }

    /**
     * The relationships that should always be loaded.
     *
     * @var array
     */
    // protected $with = ['provisionElements'];

    /**
     * The provisions that belong to the client.
     */
    public function provisionElements(): MorphMany
    {
        return $this->morphMany(ProvisionElement::class, 'recipient');
    }

    /**
     * The contacts that belong to the client.
     */
    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(Contact::class)->withPivot(['type', 'note', 'order_column'])->withTimestamps();
    }

    /**
     * Get the client contact email.
     */
    protected function contactEmail(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->contacts()?->orderBy('order_column')->firstWhere('type', '=', 'commercial')?->email ?? $this->contacts()?->orderBy('order_column')->firstWhere('type', '=', 'administration')?->email ?? $this->contacts()?->orderBy('order_column')->firstWhere('type', '=', 'executive')?->email ?? $this->email,
        );
    }

    /**
     * Get the client invoicing contact email.
     */
    protected function invoicingContactEmail(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->invoicing_email ?? $this->contacts()?->orderBy('order_column')->firstWhere('type', '=', 'invoicing')?->email ?? $this->email,
        );
    }

    /**
     * Get the client vip contact email.
     */
    protected function vipContactEmail(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->contacts()?->orderBy('order_column')->firstWhere('type', '=', 'executive')?->email ?? $this->contactEmail ?? $this->email,
        );
    }

    /**
     * Resolve the primary contact display info (name and phone) for reports.
     *
     * @return array{name: ?string, phone: ?string}|null
     */
    public function primaryPhoneContactInfo(): ?array
    {
        $roles = [
            ContactRoleEnum::Commercial->value,
            ContactRoleEnum::Executive->value,
            ContactRoleEnum::Administration->value,
        ];

        $contacts = $this->contacts->sortBy(fn (Contact $contact) => $contact->pivot?->order_column ?? PHP_INT_MAX);

        $selectedContact = null;

        foreach ($roles as $role) {
            $selectedContact = $contacts->first(
                fn (Contact $contact): bool => $contact->pivot?->type === $role && filled($contact->phone)
            );

            if ($selectedContact !== null) {
                break;
            }
        }

        if ($selectedContact === null) {
            foreach ($roles as $role) {
                $selectedContact = $contacts->first(
                    fn (Contact $contact): bool => $contact->pivot?->type === $role
                );

                if ($selectedContact !== null) {
                    break;
                }
            }
        }

        $name = $selectedContact ? trim((string) $selectedContact->name) : null;
        $name = filled($name) ? $name : null;

        $phone = filled($selectedContact?->phone)
            ? trim((string) $selectedContact->phone)
            : (filled($this->phone) ? trim((string) $this->phone) : null);

        if ($name === null && $phone === null) {
            return null;
        }

        return [
            'name'  => $name,
            'phone' => $phone,
        ];
    }

    /**
     * The invoices that belong to the client.
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * The most recent real invoice (not cancelled, not pro forma) of the current edition.
     */
    public function latestInvoice(): ?Invoice
    {
        return $this->invoices()->currentEdition()->active()
            ->where(fn ($q) => $q->where('is_pro_forma', false)->orWhereNull('is_pro_forma'))
            ->latest('id')->first();
    }

    /**
     * The vouchers that belong to the client.
     */
    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class);
    }

    /**
     * The documents that belong to the client.
     */
    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /**
     * Get the category that owns the client.
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ClientCategory::class, 'category_id');
    }

    /**
     * The engagements that belong to the client.
     */
    public function clientEngagements(): HasMany
    {
        return $this->hasMany(ClientEngagement::class);
    }

    /**
     * The current engagement that belong to the client.
     */
    public function currentEngagement(): HasOne
    {
        return $this->hasOne(ClientEngagement::class)
            ->currentEdition();
    }

    /**
     * Get the pdf url.
     */
    protected function pdfLink(): Attribute
    {
        return Attribute::make(
            get: fn () => URL::signedRoute('pdf.client', $this->id),
        );
    }

    /**
     * Get the front edit url.
     */
    protected function frontEditLink(): Attribute
    {
        return Attribute::make(
            get: fn () => URL::signedRoute('front.client', $this->id),
        );
    }

    /**
     * Get the signed banner pickup form url.
     */
    protected function bannerPickupLink(): Attribute
    {
        return Attribute::make(
            get: fn () => URL::signedRoute('front.banner-pickup', $this->id),
        );
    }

    public function currentBannerProvisionElements(): Collection
    {
        $bannerIds = ProvisionElement::bannerProvisionIds();

        if ($bannerIds === []) {
            return collect();
        }

        return $this->currentProvisionElements
            ->filter(fn (ProvisionElement $pe): bool => in_array((int) $pe->provision_id, $bannerIds, true))
            ->values();
    }

    public function needsBannerPickupInfo(): bool
    {
        $elements = $this->currentBannerProvisionElements();

        if ($elements->isEmpty()) {
            return false;
        }

        return $elements->contains(fn (ProvisionElement $pe): bool => ! $pe->hasBannerPickupInfo());
    }

    public function bannerPickupMeta(?int $editionId = null): array
    {
        $editionId ??= AppHelper::getCurrentEditionId() ?? config('cdn.default_edition_id');

        return Arr::get($this->meta ?? [], "banner_pickup.{$editionId}", []);
    }

    public function bannerPickupStatus(?int $editionId = null): ?BannerPickupStatusEnum
    {
        $elements = $this->currentBannerProvisionElements();

        if ($elements->isEmpty()) {
            return null;
        }

        if (! $this->needsBannerPickupInfo()) {
            return BannerPickupStatusEnum::Completed;
        }

        $tracking = $this->bannerPickupMeta($editionId);

        if (filled($tracking['relaunched_at'] ?? null)) {
            return BannerPickupStatusEnum::Relaunched;
        }

        if (filled($tracking['requested_at'] ?? null)) {
            return BannerPickupStatusEnum::Requested;
        }

        return BannerPickupStatusEnum::NotRequested;
    }

    public function recordBannerPickupTracking(string $key, ?int $editionId = null): void
    {
        $editionId ??= AppHelper::getCurrentEditionId() ?? config('cdn.default_edition_id');
        $meta = $this->meta ?? [];
        Arr::set($meta, "banner_pickup.{$editionId}.{$key}", now()->toIso8601String());
        $this->meta = $meta;
        $this->save();
    }

    /**
     * Applique les informations de récupération à toutes les banderoles de l'édition courante
     * sans écraser les champs internes (précision, responsable).
     *
     * @param  array<string, mixed>  $data
     */
    public function applyBannerPickupInfo(array $data, bool $fromClient = true): int
    {
        $elements = $this->currentBannerProvisionElements();

        if ($elements->isEmpty()) {
            return 0;
        }

        foreach ($elements as $element) {
            if (array_key_exists('contact_location', $data)) {
                $element->contact_location = $data['contact_location'];
            }
            if (array_key_exists('contact_text', $data)) {
                $element->contact_text = $data['contact_text'];
            }
            if (array_key_exists('contact_date', $data) && filled($data['contact_date'])) {
                $element->contact_date = $data['contact_date'];
            }
            if (array_key_exists('contact_time', $data) && filled($data['contact_time'])) {
                $element->contact_time = $data['contact_time'];
            }
            if (array_key_exists('pickup_availability', $data)) {
                $meta = $element->meta ?? [];
                $meta['pickup_availability'] = $data['pickup_availability'];
                if (array_key_exists('pickup_days', $data)) {
                    $meta['pickup_days'] = $data['pickup_days'];
                }
                if (array_key_exists('pickup_hours', $data)) {
                    $meta['pickup_hours'] = $data['pickup_hours'];
                }
                $element->meta = $meta;
            }
            $element->save();
        }

        $this->recordBannerPickupTracking($fromClient ? 'responded_at' : 'filled_manually_at');

        return $elements->count();
    }

    /**
     * The current edition invoices that belong to the client.
     */
    public function currentInvoices(): HasMany
    {
        return $this->hasMany(Invoice::class)->where('edition_id', AppHelper::getCurrentEditionId() ?? config('cdn.default_edition_id'));
    }

    /**
     * The current edition provisions that belong to the client.
     */
    public function currentProvisionElements(): MorphMany
    {
        return $this->morphMany(ProvisionElement::class, 'recipient')->where('edition_id', AppHelper::getCurrentEditionId() ?? config('cdn.default_edition_id'));
    }

    /**
     * The current edition provisions amount for the client.
     */
    public function currentProvisionElementsAmount(): float
    {
        return $this->currentProvisionElements->pluck('price.amount')->sum();
    }

    /**
     * The current edition provisions net amount for the client.
     */
    public function currentProvisionElementsNetAmount(): float
    {
        return $this->currentProvisionElements->pluck('price.net_amount')->sum();
    }

    /**
     * The current edition provisions tax amount for the client.
     */
    public function currentProvisionElementsTaxAmount(): float
    {
        return $this->currentProvisionElements->pluck('price.tax_amount')->sum();
    }

    /**
     * Get the previous edition provisions for the client.
     */
    public function previousEditionProvisionElements(): MorphMany
    {
        // Assuming 'edition_id' for previous year is current 'edition_id' - 1
        $previousEditionId = setting('edition_id', config('cdn.default_edition_id')) - 1;

        return $this->morphMany(ProvisionElement::class, 'recipient')->where('edition_id', $previousEditionId);
    }

    /**
     * Get formatted details of previous edition provisions.
     */
    public function getPreviousEditionProvisionElementsDetails(): array
    {
        $details = [];
        foreach ($this->previousEditionProvisionElements as $provisionElement) {
            $details[] = $provisionElement->provision->name.' ('.$provisionElement->price->amount('c').')';
        }

        return $details;
    }

    /**
     * Get the client's CDN vouchers quota for the current edition.
     */
    protected function cdnVouchersQuota(): Attribute
    {
        return Attribute::make(
            get: function () {
                $provisionIds = collect(setting('voucher_cdn_provisions', []))->flatten()->filter()->map(fn ($v) => (int) $v)->values()->all();
                if (empty($provisionIds)) {
                    return 0;
                }

                return (int) $this->currentProvisionElements()
                    ->whereIn('provision_id', $provisionIds)
                    ->get()
                    ->sum(fn ($pe) => ($pe->numeric_indicator !== null && $pe->numeric_indicator !== '') ? (int) $pe->numeric_indicator : 1);
            }
        );
    }

    /**
     * Get the client's Trail des Châteaux vouchers quota for the current edition.
     */
    protected function trailVouchersQuota(): Attribute
    {
        return Attribute::make(
            get: function () {
                $provisionIds = collect(setting('voucher_trail_provisions', []))->flatten()->filter()->map(fn ($v) => (int) $v)->values()->all();
                if (empty($provisionIds)) {
                    return 0;
                }

                return (int) $this->currentProvisionElements()
                    ->whereIn('provision_id', $provisionIds)
                    ->get()
                    ->sum(fn ($pe) => ($pe->numeric_indicator !== null && $pe->numeric_indicator !== '') ? (int) $pe->numeric_indicator : 1);
            }
        );
    }

    /**
     * Get the number of assigned vouchers for current edition.
     */
    protected function assignedVouchersCount(): Attribute
    {
        return Attribute::make(
            get: function () {
                $editionId = AppHelper::getCurrentEditionId() ?? config('cdn.default_edition_id');

                return $this->vouchers()->where('edition_id', $editionId)->count();
            }
        );
    }

    /**
     * Get the number of missing vouchers for current edition.
     */
    protected function missingVouchersCount(): Attribute
    {
        return Attribute::make(
            get: fn () => max(0, $this->cdn_vouchers_quota - $this->assigned_vouchers_count)
        );
    }

    /**
     * Route notifications for the mail channel.
     *
     * @return array<string, string>|string
     */
    public function routeNotificationForMail(Notification $notification): array|string
    {
        if ($notification instanceof ClientSendInvoice) {
            return [$this->invoicingContactEmail ?? $this->contactEmail => $this->name];
        }

        if ($notification instanceof RecipientSendVipInvitation || $notification instanceof VipResponseUpdated) {
            return [$this->vipContactEmail ?? $this->contactEmail => $this->name];
        }

        return [$this->contactEmail ?? $this->email => $this->name];
    }
}
