<?php

declare(strict_types=1);

namespace Capell\Insights\Data;

use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use ReflectionProperty;
use Spatie\LaravelData\Data;

/**
 * What a queued beacon keeps of its request: the site, language and domain it was placed on, and
 * the origin it was posted to. The worker rebuilds a request from them, so the write-time checks
 * see the site as it is then, under the host and domain the visitor used.
 */
final class InsightsRequestContextData extends Data
{
    public function __construct(
        public ?int $siteId,
        public ?int $languageId,
        public ?int $siteDomainId = null,
        public ?string $origin = null,
    ) {}

    /** A beacon queued before the domain and origin were kept is unserialised without them. */
    public function __wakeup(): void
    {
        foreach (['siteDomainId', 'origin'] as $property) {
            if (! new ReflectionProperty($this, $property)->isInitialized($this)) {
                $this->{$property} = null;
            }
        }
    }

    public static function fromRequest(Request $request): self
    {
        return new self(
            siteId: self::modelKey($request->attributes->get('site'), Site::class),
            languageId: self::modelKey($request->attributes->get('language'), Language::class),
            siteDomainId: self::modelKey($request->attributes->get('site_domain'), SiteDomain::class),
            origin: $request->getSchemeAndHttpHost(),
        );
    }

    public function toRequest(): Request
    {
        $request = Request::create(($this->origin ?? '') . '/', 'POST');
        $site = $this->siteId !== null ? Site::query()->find($this->siteId) : null;
        $language = $this->languageId !== null ? Language::query()->find($this->languageId) : null;
        $siteDomain = $this->siteDomainId !== null ? SiteDomain::query()->find($this->siteDomainId) : null;

        if ($site instanceof Site) {
            $request->attributes->set('site', $site);
        }

        if ($language instanceof Language) {
            $request->attributes->set('language', $language);
        }

        if ($siteDomain instanceof SiteDomain) {
            $request->attributes->set('site_domain', $siteDomain);
        }

        return $request;
    }

    /** @param class-string<Model> $expectedClass */
    private static function modelKey(mixed $model, string $expectedClass): ?int
    {
        if (! $model instanceof $expectedClass) {
            return null;
        }

        $key = $model->getKey();

        return is_numeric($key) ? (int) $key : null;
    }
}
