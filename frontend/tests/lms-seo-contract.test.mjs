import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const pluginRoot = path.resolve(frontendRoot, '..', 'wp-content', 'plugins', 'iarf-network');
const seo = fs.readFileSync(path.join(pluginRoot, 'inc', 'seo-handler.php'), 'utf8');
const plugin = fs.readFileSync(path.join(pluginRoot, 'iarf-network.php'), 'utf8');

test('course SEO reads immutable published projections through the public access policy', () => {
    assert.match(seo, /IARF_LMS_Permalink_Service::resolve_course/);
    assert.match(seo, /get_course\( \$course->id, 0 \)/);
    assert.match(seo, /IARF_LMS_Access_Policy::can_view_overview\( \$course, 0 \)/);
    assert.match(seo, /enrich_course_response\( \$course, \$requested, false, false \)/);
    assert.match(seo, /get_courses\( 'all', 0, array\( 'fields' => 'card' \) \)/);
});

test('course catalogue is crawlable, canonical, and structured', () => {
    assert.match(seo, /function iarf_lms_render_public_catalogue_ssr/);
    assert.match(seo, /iarf-lms-ssr-catalogue/);
    assert.match(seo, /E-Learning Platform/);
    assert.match(seo, /courses, webinars, discussion series, and event recordings/);
    assert.doesNotMatch(seo, /Explore public courses/);
    assert.match(seo, /home_url\( '\/network\/courses\/' \)/);
    assert.match(seo, /'@type'\s*=>\s*'CollectionPage'/);
    assert.match(seo, /'@type'\s*=>\s*'ItemList'/);
    assert.match(seo, /'numberOfItems'\s*=>\s*count\( \$list \)/);
});

test('Partner Learning SSR renders a discovery link without traversing the hidden catalogue', () => {
    const start = seo.indexOf('function iarf_lms_get_partner_learning_for_seo');
    const end = seo.indexOf('function iarf_lms_filter_seo_document');
    const partnerSsr = seo.slice(start, end);
    assert.doesNotMatch(partnerSsr, /->projection\(/);
    assert.doesNotMatch(partnerSsr, /rest_do_request|\$item\['external_url'\]/);
    assert.match(partnerSsr, /Learn with our partners/);
    assert.match(partnerSsr, /id="partner-learning-heading"/);
    assert.match(partnerSsr, /Running Series/);
    assert.match(partnerSsr, /At your own pace/);
    assert.match(partnerSsr, /Past courses and webinars/);
    assert.match(partnerSsr, /Browse partner resources in the Library/);
});

test('JavaScript catalogue load does not paint the no-script fallback first', () => {
    assert.match(
        plugin,
        /\$inner_html = '<noscript>' \. iarf_lms_render_public_catalogue_ssr\(\) \. '<\/noscript>';/,
    );
});

test('public course no-script SSR shares the app frame without flashing before React', () => {
    assert.match(plugin, /\$preview_html = iarf_lms_course_article_html\( \$c \);/);
    assert.match(
        plugin,
        /iarf_network_route_loading_markup\( \$loading_variant, \$loading_label \)/,
    );
    assert.match(
        plugin,
        // The skeleton and the full-height frame it sits in both give way to the overview.
        /'<noscript><style>#iarf-network-app-root \.iarf-app-loading,#iarf-network-app-root \.iarf-course-item-frame\{display:none!important\}<\/style>'/,
    );
    assert.match(plugin, /\. \$preview_html/);
    assert.match(seo, /class='iarf-app-frame iarf-public-course-ssr-frame'/);
    assert.match(seo, /class='iarf-course-view-shell iarf-ssr-preview'/);
    assert.match(plugin, /\.iarf-app-frame\{[^}]*max-width:1400px[^}]*padding:12px 10px/);
    // The course page is borderless and full width from its first paint (lessons plan 8.2).
    assert.match(
        plugin,
        /\.iarf-course-view-shell\{[^}]*min-height:calc\(100vh - 100px\)[^}]*border:0!important[^}]*border-radius:0/,
    );
    assert.match(
        plugin,
        /@media \(min-width:640px\)[^{]*\{[^}]*\.iarf-app-frame\{padding:32px 24px\}/,
    );
    assert.match(
        plugin,
        /@media \(min-width:1024px\)[^{]*\{[^}]*\.iarf-app-frame\{padding-right:32px;padding-left:32px\}/,
    );
});

test('public course overviews provide Course schema, alternates, and route-aware robots', () => {
    assert.match(seo, /'@type'\s*=>\s*'Course'/);
    assert.match(seo, /'instructor'\s*=>\s*iarf_lms_seo_contributors/);
    assert.match(seo, /'provider'\s*=>/);
    assert.match(seo, /'inLanguage'\s*=>/);
    assert.match(seo, /'@type'\s*=>\s*'BreadcrumbList'/);
    assert.match(seo, /\$document\['alternates'\]/);
    assert.match(seo, /! iarf_lms_is_course_overview_route\( \$course \)/);
    assert.match(seo, /fallback_used/);
});

test('Network utility routes remain out of indexes and courses own a sitemap', () => {
    assert.match(seo, /\$document\['robots'\]\['noindex'\]\s*=\s*true/);
    assert.match(seo, /\$document\['canonical'\]\s*=\s*''/);
    assert.match(seo, /class IARF_LMS_Sitemap_Provider/);
    assert.match(seo, /\$this->name\s*=\s*'courses'/);
    assert.match(
        seo,
        /wp_register_sitemap_provider\( 'courses', new IARF_LMS_Sitemap_Provider\(\) \)/,
        'the registry key must match the public provider name used by WordPress sitemap rewrites',
    );
    assert.match(seo, /IARF_LMS_Permalink_Service::course_url/);
    assert.match(seo, /'is_catalogue'\s*=>\s*true/);
    assert.match(seo, /home_url\( '\/network\/courses\/' \)/);
    assert.match(seo, /iarf_lms_is_production_canary/);
});

test('site SEO policy excludes utilities and publishes a correct robots contract', () => {
    const robots = fs.readFileSync(path.join(frontendRoot, 'public', 'robots.txt'), 'utf8');

    assert.match(seo, /function iarf_site_nonindexable_page_paths/);
    assert.match(seo, /wp_sitemaps_posts_query_args/);
    assert.match(seo, /add_filter\( 'robots_txt'/);
    assert.match(robots, /User-agent: \*/);
    assert.match(robots, /Disallow: \/wp-admin\//);
    assert.match(robots, /Allow: \/wp-admin\/admin-ajax\.php/);
    assert.match(robots, /Sitemap: https:\/\/example\.org\/wp-sitemap\.xml/);
});
