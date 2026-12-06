<?php

namespace App\Services\Scraper;

use Exception;
use Illuminate\Http\Client\Response;
use Jez500\WebScraperForLaravel\AbstractWebScraper;
use Jez500\WebScraperForLaravel\Drivers\HttpDriver;
use Jez500\WebScraperForLaravel\WebScraperHttp;

/**
 * Le pilote HTTP de jez500/web-scraper-for-laravel renvoie le corps de la
 * réponse quel que soit son code : une page « 429 Too Many Requests » (la
 * limite de Shopify, sur valrhona-collection.com) était lue comme la page du
 * produit, sans prix, donc « en rupture », puis « de nouveau disponible » au
 * passage suivant. Et elle était mise en cache.
 *
 * Ici, une réponse qui dit « réessayez plus tard » (408, 425, 429, 5xx) ou une
 * connexion impossible lève une exception : rien n'est mis en cache, et
 * ScrapeUrl sait que la page n'a pas été lue (fetch_failed). Les autres codes
 * (404 d'un produit retiré, par exemple) gardent le comportement d'origine.
 */
class StrictHttpDriver extends HttpDriver
{
    protected const RETRY_LATER_STATUSES = [408, 425, 429];

    public function fetch(AbstractWebScraper $scraper): string
    {
        if (! $scraper instanceof WebScraperHttp) {
            throw new Exception('The HTTP driver can only be used with WebScraperHttp instances.');
        }

        $response = $scraper->getRequest()->get($scraper->getUrl());

        if (self::isTemporaryFailure($response)) {
            $response->throw();
        }

        return $response->body();
    }

    public static function isTemporaryFailure(Response $response): bool
    {
        return $response->serverError() || in_array($response->status(), self::RETRY_LATER_STATUSES, true);
    }
}
