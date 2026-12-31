<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Schema\Tags;

use Statamic\Tags\Parameters;
use Statamic\Tags\Tags;
use UAMSWeb\Aether\Schema\Templates\SchemaOutputService;

/**
 * Single Antlers tag for JSON-LD schema output.
 *
 * Usage: {{ schema_ld_json }} or with overrides:
 * {{ schema_ld_json subject="entry-id" website="entry-id" webpage="entry-id" main_content="entry-id" }}
 *
 * Resolves the current entry/term from the route, runs the Schema Templates
 * cascade (site → section → blueprint → entry), and if enabled outputs
 * <script type="application/ld+json">...schema...</script>. Optional parameters
 * override the cascade for each slot with a schema_objects entry id.
 *
 * A page that shows an entry at an address other than the entry's own passes that
 * address as `page_url`, and may name the types of the main content node:
 * {{ schema_ld_json :page_url="permalink" main_content_type="Person|IndividualPhysician" }}
 */
class SchemaLdJson extends Tags
{
    /**
     * @return string Script tag with JSON-LD or empty string
     */
    public function index(): string
    {
        /** @var Parameters $params */
        $params = $this->params;

        $subjectParam = $params->get('subject');
        $websiteParam = $params->get('website');
        $webpageParam = $params->get('webpage');
        $mainContentParam = $params->get('main_content');
        $pageUrlParam = $params->get('page_url');
        $mainContentTypeParam = $params->get('main_content_type');

        /** @var array{subject?: string, website?: string, webpage?: string, main_content?: string, page_url?: string, main_content_type?: string} $tagParams */
        $tagParams = [];

        if (is_string($subjectParam)) {
            $tagParams['subject'] = $subjectParam;
        }

        if (is_string($websiteParam)) {
            $tagParams['website'] = $websiteParam;
        }

        if (is_string($webpageParam)) {
            $tagParams['webpage'] = $webpageParam;
        }

        if (is_string($mainContentParam)) {
            $tagParams['main_content'] = $mainContentParam;
        }

        if (is_string($pageUrlParam)) {
            $tagParams['page_url'] = $pageUrlParam;
        }

        if (is_string($mainContentTypeParam)) {
            $tagParams['main_content_type'] = $mainContentTypeParam;
        }

        return app(SchemaOutputService::class)->outputForCurrentContext($tagParams);
    }
}
