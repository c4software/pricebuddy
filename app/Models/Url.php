<?php

namespace App\Models;

use App\Services\AutoCreateStore;
use App\Services\Helpers\AffiliateHelper;
use App\Services\Helpers\CurrencyHelper;
use App\Services\ScrapeUrl;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Product URL.
 *
 * @property ?string $url
 * @property string $product_name_short
 * @property string $product_name
 * @property string $store_name
 * @property string $buy_url
 * @property string $product_url
 * @property string $average_price
 * @property string $latest_price_formatted
 * @property ?string $previous_price_formatted
 * @property ?Store $store
 * @property ?Product $product
 * @property ?int $store_id
 * @property Collection $prices
 */
class Url extends Model
{
    /** @use HasFactory<\Database\Factories\UrlFactory> */
    use HasFactory;

    public static function booted()
    {
        static::deleted(function (Url $url) {
            $url->prices()->delete();
            $url->product->updatePriceCache();
        });
    }

    protected $guarded = [];

    /***************************************************
     * Relationships.
     **************************************************/

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function prices(): HasMany
    {
        return $this->hasMany(Price::class)->latest('created_at');
    }

    public function latestPrice(): HasMany
    {
        return $this->prices()->limit(1);
    }

    /***************************************************
     * Attributes.
     **************************************************/

    public function productNameShort(): Attribute
    {
        return Attribute::make(
            get: fn() => $this->product->title_short ?? 'Unknown'
        );
    }

    public function productName(): Attribute
    {
        return Attribute::make(
            get: fn() => $this->product->title ?? 'Unknown product'
        );
    }

    public function storeName(): Attribute
    {
        return Attribute::make(
            get: fn() => Str::limit(($this->store->name ?? 'Missing store'), 100)
        );
    }

    protected function buyUrl(): Attribute
    {
        return Attribute::make(
            get: fn() => AffiliateHelper::new()->parseUrl($this->url)
        );
    }

    protected function productUrl(): Attribute
    {
        return Attribute::make(
            get: fn() => $this->product?->action_urls['view'] ?? '/'
        );
    }

    protected function latestPriceFormatted(): Attribute
    {
        return Attribute::make(
            get: fn() => CurrencyHelper::toDisplayString(
                $this->latestPrice()->first()->price ?? 0,
                locale: $this->store?->locale,
                iso: $this->store?->currency
            )
        );
    }

    protected function previousPriceFormatted(): Attribute
    {
        return Attribute::make(
            get: function () {
                $prices = $this->prices()->orderBy('created_at', 'desc')->take(2)->get();

                if ($prices->count() < 2) {
                    return null;
                }

                return CurrencyHelper::toDisplayString(
                    $prices->last()->price ?? 0,
                    locale: $this->store?->locale,
                    iso: $this->store?->currency
                );
            },
        );
    }

    /**
     * Price trend for lowest priced store.
     */
    public function averagePrice(): Attribute
    {
        return Attribute::make(
            get: function ($value) {
                $avg = $this->prices()->avg('price') ?? 0;

                return CurrencyHelper::toString(round($avg, 2));
            },
        );
    }

    /***************************************************
     * Helpers.
     **************************************************/

    public function scrape(): array
    {
        return $this->url ? ScrapeUrl::new($this->url)->scrape() : [];
    }

    public static function createFromUrl(string $url, ?int $productId = null, ?int $userId = null, bool $createStore = true): Url|false
    {
        $userId = $userId ?? auth()->id();

        if ($createStore) {
            AutoCreateStore::createStoreFromUrl($url);
        }

        $scrape = ScrapeUrl::new($url)->scrape();

        /** @var ?Store $store */
        $store = data_get($scrape, 'store');

        if (! $store || ! data_get($scrape, 'price')) {
            return false;
        }

        if (is_null($productId) && ! $userId) {
            throw new AuthorizationException('User is required to create a product.');
        }

        // Product, url and initial price are created together so a failure
        // can't leave a product behind without a price.
        return DB::transaction(function () use ($url, $scrape, $store, $productId, $userId): Url {
            if (is_null($productId)) {
                $image = data_get($scrape, 'image');

                $productId = Product::create([
                    'title' => Str::limit(data_get($scrape, 'title'), ScrapeUrl::MAX_STR_LENGTH),
                    'image' => strlen($image) < ScrapeUrl::MAX_STR_LENGTH ? $image : null,
                    'user_id' => $userId,
                    'favourite' => true,
                ])->id;
            }

            /** @var Url $urlModel */
            $urlModel = self::create([
                'url' => $url,
                'store_id' => $store->getKey(),
                'product_id' => $productId,
            ]);

            $urlModel->updatePrice(data_get($scrape, 'price'));

            return $urlModel;
        });
    }

    public function updatePrice(int|float|string|null $price = null): Price|Model|null
    {
        logger()->info("Updating price for URL: '{$this->url}'", [
            'url_id' => $this->id,
            'store_id' => $this->store_id,
            'provided_price' => $price,
        ]);

        if (! $this->store_id) {
            return null;
        }

        if (is_null($price) || $price === '') {
            $scrape = $this->scrape();
            $scrapedPrice = data_get($scrape, 'price');
            $missingPrice = is_null($scrapedPrice) || $scrapedPrice === '';

            // Page non lue (429, 5xx, site injoignable) : on ne sait rien du
            // stock, le dernier prix reste. Sinon un site qui limite les
            // requêtes alternait « plus disponible » et « de nouveau
            // disponible » à chaque passage.
            if ($missingPrice && data_get($scrape, 'fetch_failed')) {
                logger()->warning("Page not fetched, price unchanged for URL: '{$this->url}'", [
                    'url_id' => $this->id,
                    'store_id' => $this->store_id,
                ]);

                return $this->prices()->latest('created_at')->first();
            }

            $price = $missingPrice ? CurrencyHelper::OUT_OF_STOCK_PRICE : $scrapedPrice;
        }

        // Only create a new price entry if the price changed OR the date is different
        $priceFloat = CurrencyHelper::toFloat($price, locale: $this->store?->locale, iso: $this->store?->currency);

        /** @var ?Price $lastPrice */
        $lastPrice = $this->prices()->latest('created_at')->first();

        /** If the last price exists, compare it with the current price. The new price will only be created if it differs from the last price. */
        if ($lastPrice) {
            $lastPriceValue = round((float) $lastPrice->price, 2);
            $currentValue = round($priceFloat, 2);

            if ($currentValue === $lastPriceValue) {
                return $lastPrice;
            }
        }

        return $this->prices()->create([
            'price' => $priceFloat,
            'store_id' => $this->store_id,
        ]);
    }

    /**
     * Get the last price the user was notified for.
     */
    public function lastNotifiedPrice(): Price|Model|null
    {
        return $this->prices()
            ->orderBy('created_at')
            ->where('notified', true)
            ->first();
    }

    /**
     * Only notify if the price has changed.
     */
    public function shouldNotifyOnPrice(Price $price): bool
    {
        /** @var ?Price $lastNotified */
        $lastNotified = $this->lastNotifiedPrice();

        if (! $lastNotified) {
            return true;
        }

        $pricesQuery = $this->prices()
            ->orderBy('created_at')
            ->where('created_at', '>=', (string) $lastNotified->created_at);

        $all = $pricesQuery->count();
        $samePrice = $pricesQuery->where('price', $price->price)->count();

        return $all > $samePrice;
    }
}
