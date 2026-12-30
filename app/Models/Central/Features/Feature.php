<?php

namespace App\Models\Central\Features;

use App\Concerns\HasPublicUuid;
use App\Enums\Central\Features\PeriodEnum;
use App\Enums\Central\Features\QuotaScopeEnum;
use App\Enums\Central\Features\ValueTypeEnum;
use App\Models\Central\Plans\PlanFeature;
use App\Services\Central\Plans\PublicPlanCatalog;
use Database\Factories\Central\FeatureFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * @property ValueTypeEnum $value_type
 * @property QuotaScopeEnum $quota_scope
 * @property PeriodEnum $period
 */
#[Fillable(['code', 'name', 'value_type', 'unit', 'quota_scope', 'period'])]
#[UseFactory(FeatureFactory::class)]
class Feature extends Model
{
    /** @use HasFactory<FeatureFactory> */
    use CentralConnection, HasFactory, HasPublicUuid, SoftDeletes;

    public const string PRODUCTS_CODE = 'products';

    public const string LANDING_PAGES_CODE = 'landing_pages';

    public const string LANDING_PAGES_PER_PRODUCT_CODE = 'landing_pages_per_product';

    public const string LANDING_PAGE_URLS_CODE = 'landing_page_urls_per_page';

    public const string SHOPS_CODE = 'shops';

    public const string TEAM_CUSTOM_ROLES_CODE = 'team.custom_roles';

    public const string TEAM_MEMBERS_CODE = 'team.members';

    public const string SHIPPING_CARRIERS_CODE = 'shipping.carriers';

    public const string SHIPPING_PRIVATE_COURIERS_CODE = 'shipping.private_couriers';

    public const string CART_LIFETIME_CODE = 'shop.cart_lifetime_days';

    public const string DOMAINS_CODE = 'shop.additional_domains';

    /** Format du jeton `expected_state` (empreinte SHA-256 en hexadécimal). */
    public const string STATE_PATTERN = '/^[a-f0-9]{64}$/D';

    private const array STATE_FIELDS = [
        'uuid', 'code', 'name', 'value_type', 'unit', 'quota_scope', 'period', 'is_active', 'deleted_at',
    ];

    protected $attributes = ['is_active' => false];

    protected static function booted(): void
    {
        $invalidate = static function (self $feature): void {
            $feature->getConnection()->afterCommit(fn () => app(PublicPlanCatalog::class)->invalidate());
        };
        static::saved($invalidate);
        static::deleted($invalidate);
        static::restored($invalidate);
        static::updating(function (self $feature): void {
            if ($feature->isDirty('code')) {
                throw new LogicException('A commercial feature code is immutable.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'value_type' => ValueTypeEnum::class,
            'quota_scope' => QuotaScopeEnum::class,
            'period' => PeriodEnum::class,
            'is_active' => 'boolean',
        ];
    }

    /** @return Attribute<string, string> */
    protected function code(): Attribute
    {
        return Attribute::make(set: fn (string $value): string => strtolower(trim($value)));
    }

    public function isSystem(): bool
    {
        return in_array($this->code, [
            self::SHOPS_CODE, self::PRODUCTS_CODE, self::TEAM_CUSTOM_ROLES_CODE, self::TEAM_MEMBERS_CODE,
            self::SHIPPING_CARRIERS_CODE, self::SHIPPING_PRIVATE_COURIERS_CODE, self::CART_LIFETIME_CODE, self::DOMAINS_CODE,
            self::LANDING_PAGES_CODE, self::LANDING_PAGE_URLS_CODE, self::LANDING_PAGES_PER_PRODUCT_CODE,
        ], true);
    }

    /** @return HasMany<PlanFeature, $this> */
    public function planFeatures(): HasMany
    {
        return $this->hasMany(PlanFeature::class);
    }

    /** Empreinte de l'état courant, utilisée pour détecter les modifications concurrentes. */
    public function managementState(): string
    {
        return hash('sha256', json_encode($this->only(self::STATE_FIELDS), JSON_THROW_ON_ERROR));
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
