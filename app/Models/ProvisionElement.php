<?php

namespace App\Models;

use App\Classes\Price;
use App\Traits\Editionable;
use App\Enums\MediaStatusEnum;
use App\Services\InvoiceService;
use Spatie\MediaLibrary\HasMedia;
use Spatie\EloquentSortable\Sortable;
use Illuminate\Database\Eloquent\Model;
use App\Enums\ProvisionElementStatusEnum;
use Illuminate\Database\Eloquent\Builder;
use Spatie\EloquentSortable\SortableTrait;
use App\Observers\ProvisionElementObserver;
use Spatie\MediaLibrary\InteractsWithMedia;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;

#[ObservedBy([ProvisionElementObserver::class])]
class ProvisionElement extends Model implements HasMedia, Sortable
{
    use Editionable;
    use HasFactory;
    use InteractsWithMedia;
    use SoftDeletes;
    use SortableTrait;

    /**
     * The attributes that aren't mass assignable.
     *
     * @var array
     */
    protected $guarded = [];

    /**
     * The relationships that should always be loaded.
     *
     * @var array
     */
    protected $with = ['provision', 'edition', 'recipient'];

    /**
     * The accessors to append to the model's array form.
     *
     * @var array
     */
    protected $appends = ['vip_name', 'recipient_vip_contact_email'];

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'status'        => ProvisionElementStatusEnum::class,
            'media_status'  => MediaStatusEnum::class,
            'due_date'      => 'date',
            'contact_date'  => 'date',
            'tracking_date' => 'date',
            'vip_guests'    => 'array',
            'meta'          => 'array',
        ];
    }

    /**
     * The provision that belong to the provision.
     */
    public function recipient(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The client that belong to the provision.
     */
    public function client(): HasOne
    {
        return $this->hasOne(Client::class, 'id', 'recipient_id');
    }

    /**
     * The client contact email that belong to the provision.
     */
    public function recipientContactEmail(): Attribute
    {
        $value = null;
        if ($this->recipient instanceof Client) {
            $value = $this->recipient?->contactEmail;
        } elseif ($this->recipient instanceof Contact) {
            $value = $this->recipient?->email;
        }

        return Attribute::make(
            get: fn () => $value,
        );
    }

    /**
     * The client vip email that belong to the provision.
     */
    public function recipientVipContactEmail(): Attribute
    {
        $value = null;
        if ($this->recipient instanceof Client) {
            $value = $this->recipient?->vipContactEmail;
        } elseif ($this->recipient instanceof Contact) {
            $value = $this->recipient?->email;
        }

        return Attribute::make(
            get: fn () => $value,
        );
    }

    public const VIP_CATEGORIES = [
        'individual'        => 'Individu',
        'company'           => 'Entreprise',
        'sponsor'           => 'Sponsor',
        'partner'           => 'Partenaire',
        'town_council'      => 'Conseil municipal',
        'general_council'   => 'Conseil général',
        'states_council'    => 'Conseil d\'État',
        'national_council'  => 'Conseil national',
        'council_of_states' => 'Conseil des États',
        'committee'         => 'Comité (CDN)',
        'committee_trail'   => 'Comité (Trail)',
        'trail'             => 'Trail',
        'swisslife'         => 'Swisslife',
    ];

    /**
     * Get the client vip contact name.
     */
    protected function vipName(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->recipient?->last_name ?? $this->recipient?->name ?? $this->recipient?->long_name,
        );
    }

    /**
     * Get the human-readable label for the VIP category.
     */
    protected function vipCategoryLabel(): Attribute
    {
        return Attribute::make(
            get: fn () => self::VIP_CATEGORIES[$this->vip_category] ?? $this->vip_category,
        );
    }

    /**
     * The provision that belong to the provision.
     */
    public function provision(): BelongsTo
    {
        return $this->belongsTo(Provision::class);
    }

    /**
     * The contact that belong to the provision.
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * The dicastry that belong to the provision.
     */
    public function dicastry(): BelongsTo
    {
        return $this->belongsTo(Dicastry::class);
    }

    /**
     * The edition that belong to the provision.
     */
    public function edition(): BelongsTo
    {
        return $this->belongsTo(Edition::class);
    }

    /**
     * Get the provision element's price.
     */
    protected function price(): Attribute
    {
        return Attribute::make(
            get: fn () => Price::of($this->cost)->taxRate($this->tax_rate)->includeTaxInPrice($this->include_vat ?? false),
        );
    }

    protected static function booted(): void
    {
        static::saved(function (self $element) {
            InvoiceService::flushCache();
            InvoiceService::syncDraftInvoiceWith($element);
        });
        static::deleted(function (self $element) {
            InvoiceService::flushCache();
            InvoiceService::syncDraftInvoiceWith($element, removed: true);
        });
    }

    /**
     * A provision is invoiceable when it has a product (own flag, otherwise the provision's product).
     */
    public function isInvoiceable(): bool
    {
        if (in_array($this->status, [ProvisionElementStatusEnum::Cancelled, ProvisionElementStatusEnum::Suspended], true)) {
            return false;
        }

        return (bool) ($this->has_product ?? ($this->provision?->product_id !== null));
    }

    /**
     * The invoice position built from this provision element.
     *
     * @return array<string, mixed>
     */
    public function invoicePosition(): array
    {
        return [
            'provision_element_id' => $this->id,
            'name'                 => $this->provision?->name,
            'quantity'             => $this->quantity,
            'unit'                 => $this->unit,
            'cost'                 => $this->cost,
            'tax_rate'             => $this->tax_rate,
            'discount'             => $this->discount,
            'include_vat'          => $this->include_vat,
        ];
    }

    /**
     * Get the provision element's name.
     */
    protected function name(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->provision?->name,
        );
    }

    /**
     * Scope a query to only include current edition.
     */
    public function scopeCurrentEdition(Builder $query): void
    {
        $query->where('edition_id', session()->get('edition_id') ?? setting('edition_id', config('cdn.default_edition_id')));
    }

    /**
     * Identifiants des prestations configurées pour les banderoles dans les paramètres.
     *
     * @return array<int, int>
     */
    public static function bannerProvisionIds(): array
    {
        return collect(setting('reports_banners_provisions', []))
            ->flatten()
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    public function isBannerProvision(): bool
    {
        return in_array((int) $this->provision_id, self::bannerProvisionIds(), true);
    }

    public function getPickupAvailabilityAttribute(): ?string
    {
        $value = data_get($this->meta, 'pickup_availability');

        return filled($value) ? (string) $value : null;
    }

    public function hasBannerPickupInfo(): bool
    {
        return filled($this->contact_location)
            || filled($this->contact_text)
            || filled($this->pickup_availability)
            || filled($this->contact_date);
    }

    /**
     * Resolve the recipient contact label (name and phone) for compact display in reports.
     */
    public function recipientPhoneContactLabel(): ?string
    {
        if ($this->contact instanceof Contact) {
            $label = $this->formatContactLabel($this->contact->name, $this->contact->phone);

            if ($label !== null) {
                return $label;
            }
        }

        if ($this->recipient instanceof Client) {
            $info = $this->recipient->primaryPhoneContactInfo();

            return $info !== null ? $this->formatContactLabel($info['name'], $info['phone']) : null;
        }

        if ($this->recipient instanceof Contact) {
            return $this->formatContactLabel($this->recipient->name, $this->recipient->phone);
        }

        return null;
    }

    private function formatContactLabel(?string $name, ?string $phone): ?string
    {
        $cleanName = filled(trim((string) $name)) ? trim((string) $name) : null;
        $cleanPhone = filled(trim((string) $phone)) ? trim((string) $phone) : null;

        $parts = array_values(array_filter([$cleanName, $cleanPhone], fn (?string $value): bool => $value !== null));

        return $parts !== [] ? implode(' · ', $parts) : null;
    }
}
