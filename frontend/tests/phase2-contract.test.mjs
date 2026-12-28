import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import ts from 'typescript';
import os from 'node:os';
import { execFileSync } from 'node:child_process';
import {
    isFirstPartyTestArtifact,
    isUnshippedCalendarSource,
    verifyPortablePackageContents,
} from '../scripts/check-artifact.mjs';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const routeInventory = JSON.parse(
    fs.readFileSync(
        path.join(
            repoRoot,
            '../wp-content/plugins/iarf-network/config/route-policy-inventory.json',
        ),
        'utf8',
    ),
);

function listSourceFiles(dir) {
    return fs.readdirSync(path.join(repoRoot, dir), { withFileTypes: true }).flatMap((entry) => {
        const relative = path.join(dir, entry.name);
        if (entry.isDirectory()) {
            return listSourceFiles(relative);
        }
        return entry.isFile() && /\.(tsx?|jsx?)$/.test(entry.name) ? [relative] : [];
    });
}

function findObjectCallEnd(source, start) {
    const open = source.indexOf('({', start);
    if (open < 0) return -1;

    let depth = 0;
    let quote = null;
    let escaped = false;

    for (let index = open; index < source.length; index += 1) {
        const char = source[index];

        if (quote) {
            if (escaped) {
                escaped = false;
                continue;
            }
            if (char === '\\') {
                escaped = true;
                continue;
            }
            if (char === quote) quote = null;
            continue;
        }

        if (char === '"' || char === "'" || char === '`') {
            quote = char;
            continue;
        }

        if (char === '/' && source[index + 1] === '/') {
            const newline = source.indexOf('\n', index);
            index = newline < 0 ? source.length : newline;
            continue;
        }

        if (char === '/' && source[index + 1] === '*') {
            const close = source.indexOf('*/', index + 2);
            index = close < 0 ? source.length : close + 1;
            continue;
        }

        if (char === '{' || char === '(' || char === '[') depth += 1;
        if (char === '}' || char === ')' || char === ']') {
            depth -= 1;
            if (depth === 0) return index + 1;
        }
    }

    return -1;
}

function usesDeclaredPushFreshness(source, start, factorySource) {
    const consumer = ts.createSourceFile(
        'consumer.tsx',
        source,
        ts.ScriptTarget.Latest,
        true,
        ts.ScriptKind.TSX,
    );
    const factory = ts.createSourceFile('factory.ts', factorySource, ts.ScriptTarget.Latest, true);
    const declaration = factory.statements.find(
        (node) =>
            ts.isFunctionDeclaration(node) &&
            node.name?.text === 'pushDevicesQueryOptions' &&
            node.modifiers?.some((modifier) => modifier.kind === ts.SyntaxKind.ExportKeyword),
    );
    const returned = declaration?.body?.statements.find(ts.isReturnStatement)?.expression;
    if (!returned || !ts.isObjectLiteralExpression(returned)) return false;
    const freshness = returned.properties.find(
        (property) =>
            ts.isPropertyAssignment(property) && property.name.getText(factory) === 'staleTime',
    )?.initializer;
    if (!freshness || !ts.isNumericLiteral(freshness) || !Number.isFinite(Number(freshness.text)))
        return false;
    const localNames = consumer.statements
        .filter(ts.isImportDeclaration)
        .filter((node) => node.moduleSpecifier.text === '@/shared/push/pushDevices')
        .flatMap((node) =>
            ts.isNamedImports(node.importClause?.namedBindings)
                ? node.importClause.namedBindings.elements
                      .filter(
                          (binding) =>
                              (binding.propertyName || binding.name).text ===
                              'pushDevicesQueryOptions',
                      )
                      .map((binding) => binding.name.text)
                : [],
        );
    let found = false;
    function visit(node) {
        if (ts.isCallExpression(node) && node.getStart(consumer) === start) {
            const options = node.arguments[0];
            found = Boolean(
                options &&
                ts.isObjectLiteralExpression(options) &&
                options.properties.some(
                    (property) =>
                        ts.isSpreadAssignment(property) &&
                        ts.isCallExpression(property.expression) &&
                        ts.isIdentifier(property.expression.expression) &&
                        localNames.includes(property.expression.expression.text),
                ),
            );
        }
        ts.forEachChild(node, visit);
    }
    visit(consumer);
    return found;
}

test('Network Tailwind config prefers IARF contract tokens with WordPress fallbacks', () => {
    const config = fs.readFileSync(path.join(repoRoot, 'tailwind.config.js'), 'utf8');

    assert.match(config, /var\(--iarf-color-primary,\s*var\(--wp--preset--color--primary\)\)/);
    assert.match(config, /var\(--iarf-font-body,\s*var\(--wp--preset--font-family--primary/);
    assert.match(config, /var\(--iarf-font-heading,\s*var\(--wp--preset--font-family--heading/);
});

test('Network app CSS does not redefine global IARF contract tokens', () => {
    const css = fs.readFileSync(path.join(repoRoot, 'src/index.css'), 'utf8');
    const shellCss = fs.readFileSync(path.join(repoRoot, 'src/network-shell.css'), 'utf8');
    const searchCss = fs.readFileSync(path.join(repoRoot, 'src/search/search-dialog.css'), 'utf8');

    assert.doesNotMatch(css, /--iarf-color-primary\s*:/);
    assert.doesNotMatch(css, /:root\s*\{[\s\S]*?--wp--preset--/);
    assert.doesNotMatch(shellCss, /:root\s*\{[\s\S]*?--wp--preset--/);
    assert.match(css, /\.iarf-network/);
    assert.match(css, /--iarf-ui-font-heading:[^;]*Instrument Sans/);
    assert.match(shellCss, /--iarf-ui-font-heading:[^;]*Instrument Sans/);
    assert.match(searchCss, /--iarf-font-heading[^;]*Instrument Sans/);
});

test('Network roots advertise the shared coexistence boundary', () => {
    const main = fs.readFileSync(path.join(repoRoot, 'src/main.tsx'), 'utf8');
    const shell = fs.readFileSync(path.join(repoRoot, 'src/network-shell.tsx'), 'utf8');
    const localHtml = fs.readFileSync(path.join(repoRoot, 'index.html'), 'utf8');
    const shellHtml = fs.readFileSync(path.join(repoRoot, 'shell.html'), 'utf8');
    const css = fs.readFileSync(path.join(repoRoot, 'src/index.css'), 'utf8');
    const plugin = fs.readFileSync(
        path.join(repoRoot, '../wp-content/plugins/iarf-network/iarf-network.php'),
        'utf8',
    );

    for (const source of [main, shell, localHtml, shellHtml]) {
        assert.match(source, /data-iarf-product/);
        assert.match(source, /data-iarf-app/);
        assert.match(source, /data-iarf-product-kind/);
        assert.match(source, /iarf-app/);
        assert.match(source, /iarf-app--network/);
    }

    assert.match(css, /\[data-iarf-app=[\'"]network[\'"]\]/);
    assert.match(css, /\.iarf-app--network/);
    assert.match(plugin, /function iarf_network_root_attributes/);
    assert.match(plugin, /data-iarf-product/);
    assert.match(plugin, /data-iarf-app/);
    assert.match(plugin, /data-iarf-product-kind/);
    assert.match(plugin, /iarf-app--network/);
    assert.match(plugin, /iarf-feed-container/);
    assert.match(plugin, /iarf-group-embed/);
    assert.match(plugin, /iarf-theme-embed/);
});

test('Network only depends on Pandatask bundle for Pandatask-owned routes', () => {
    const plugin = fs.readFileSync(
        path.join(repoRoot, '../wp-content/plugins/iarf-network/iarf-network.php'),
        'utf8',
    );

    assert.match(plugin, /is_pandatask_route/);
    assert.match(
        plugin,
        /#\/\(\?:network\/\)\?\(groups\|members\)\/\[\^\/\]\+\/\(tasks\|bug-tracker\|work-logs\)/,
    );
    assert.match(plugin, /wp_script_is\(\s*'pandat69-bundle',\s*'registered'\s*\)/);
    assert.doesNotMatch(
        plugin,
        /class_exists\(\s*'Pandat69_Shortcode'\s*\)\s*\)\s*\$deps\[\]\s*=\s*'pandat69-bundle'/,
    );
});

test('Network React Query calls declare explicit route freshness policies', () => {
    const missingPolicies = [];
    const pushFactory = fs.readFileSync(
        path.join(repoRoot, 'src/shared/push/pushDevices.ts'),
        'utf8',
    );

    for (const file of listSourceFiles('src')) {
        const source = fs.readFileSync(path.join(repoRoot, file), 'utf8');
        for (const pattern of [/useQuery\s*\(\s*\{/g, /useInfiniteQuery\s*\(\s*\{/g]) {
            let match;
            while ((match = pattern.exec(source))) {
                const end = findObjectCallEnd(source, match.index);
                const block = source.slice(match.index, end > 0 ? end : match.index + 500);
                if (
                    !/staleTime\s*:/.test(block) &&
                    !usesDeclaredPushFreshness(source, match.index, pushFactory)
                ) {
                    const line = source.slice(0, match.index).split(/\r?\n/).length;
                    missingPolicies.push(`${file}:${line}`);
                }
            }
        }
    }

    assert.deepEqual(missingPolicies, []);
});

test('shared push freshness requires the declared import, spread and finite policy', () => {
    const source =
        "import { pushDevicesQueryOptions } from '@/shared/push/pushDevices';\nuseQuery({ ...pushDevicesQueryOptions(7), enabled: true });";
    const start = source.indexOf('useQuery(');
    const factory = 'export function pushDevicesQueryOptions() { return { staleTime: 15_000 }; }';
    assert.equal(usesDeclaredPushFreshness(source, start, factory), true);
    assert.equal(
        usesDeclaredPushFreshness(
            source,
            start,
            factory.replace('staleTime: 15_000', 'retry: false'),
        ),
        false,
    );
    assert.equal(
        usesDeclaredPushFreshness(source, start, factory.replace('15_000', 'Infinity')),
        false,
    );
    const wrongImport = source.replace('@/shared/push/pushDevices', '@/other');
    assert.equal(
        usesDeclaredPushFreshness(wrongImport, wrongImport.indexOf('useQuery('), factory),
        false,
    );
    assert.equal(
        usesDeclaredPushFreshness(
            source.replace('...pushDevicesQueryOptions(7)', '...unknownOptions(7)'),
            start,
            factory,
        ),
        false,
    );
});

test('Network raw activity HTML keeps internal links inside the React app', () => {
    const activityUtils = fs.readFileSync(
        path.join(repoRoot, 'src/features/activity/components/activityUtils.ts'),
        'utf8',
    );
    const activityHeader = fs.readFileSync(
        path.join(repoRoot, 'src/features/activity/components/ActivityHeader.tsx'),
        'utf8',
    );
    const activityContent = fs.readFileSync(
        path.join(repoRoot, 'src/features/activity/components/ActivityContent.tsx'),
        'utf8',
    );

    assert.match(activityUtils, /export const handleInternalNetworkLinkClick/);
    assert.match(activityUtils, /url\.origin !== window\.location\.origin/);
    assert.match(activityUtils, /!\s*path\.startsWith\(`\$\{root\}\/`\)/);
    assert.match(activityUtils, /anchor\.target && anchor\.target !== '_self'/);
    assert.match(activityUtils, /navigate\(path\)/);
    assert.match(activityHeader, /useNavigate/);
    assert.match(activityHeader, /handleInternalNetworkLinkClick\(event,\s*navigate\)/);
    assert.match(activityContent, /useNavigate/);
    assert.match(activityContent, /handleInternalNetworkLinkClick\(e,\s*navigate\)/);
    assert.match(activityContent, /handleInternalNetworkLinkClick\(event,\s*navigate\)/);
});

test('Activity images use bounded renditions and lightboxes upgrade to originals on zoom', () => {
    const activityContent = fs.readFileSync(
        path.join(repoRoot, 'src/features/activity/components/ActivityContent.tsx'),
        'utf8',
    );
    const attachments = fs.readFileSync(
        path.join(repoRoot, 'src/features/activity/components/ActivityAttachments.tsx'),
        'utf8',
    );
    const photoCollage = fs.readFileSync(
        path.join(repoRoot, 'src/features/activity/components/PhotoCollage.tsx'),
        'utf8',
    );
    const lightbox = fs.readFileSync(
        path.join(repoRoot, 'src/shared/components/Lightbox.tsx'),
        'utf8',
    );

    assert.match(photoCollage, /img\.card_url\s*\|\|\s*img\.thumbnail\s*\|\|\s*img\.url/);
    assert.match(photoCollage, /img\.url\s*\|\|\s*img\.card_url\s*\|\|\s*img\.thumbnail/);
    assert.match(attachments, /openLightbox\(group\.items,\s*index\)/);
    assert.match(attachments, /<DiagramGallery/);
    assert.match(activityContent, /<PictureGroups/);
    assert.match(lightbox, /\[showThumbnails,\s*setShowThumbnails\]\s*=\s*useState\(true\)/);
    assert.match(lightbox, /requestOriginal\(currentIndex\)/);
    assert.match(lightbox, /loadedOriginals\[currentIndex\]\s*\|\|\s*currentImage\?\.url/);
    assert.match(
        lightbox,
        /currentImage\.download_url\s*\|\|\s*currentImage\.original_url\s*\|\|\s*currentImage\.url/,
    );
});

test('The shared lightbox plays video media without applying image zoom controls', () => {
    const lightbox = fs.readFileSync(
        path.join(repoRoot, 'src/shared/components/Lightbox.tsx'),
        'utf8',
    );

    assert.match(lightbox, /const isVideoMedia/);
    assert.match(lightbox, /media\?\.type\?\.startsWith\('video\/'\)/);
    assert.match(lightbox, /<video[\s\S]*?controls[\s\S]*?playsInline[\s\S]*?preload="metadata"/);
    assert.match(lightbox, /\{!isVideo && \([\s\S]*?Zoom out/);
    assert.match(lightbox, /aria-label=\{viewerLabel\}/);
    assert.match(lightbox, /isVideo\s*\?\s*__\('Download video', 'iarf-network'\)/);
});

test('Messages declare attachment projections and refresh attached realtime messages', () => {
    const chat = fs.readFileSync(
        path.join(repoRoot, 'src/features/messaging/components/ChatArea.tsx'),
        'utf8',
    );
    const messageTypes = fs.readFileSync(path.join(repoRoot, 'src/types/index.ts'), 'utf8');
    // Stable IDs, legacy-markup separation and editing are exercised by mounted upload/history fixtures.
    assert.match(chat, /msg\.has_attachment[\s\S]*?invalidateQueries/);
    assert.match(messageTypes, /export interface MessageAttachment/);
});

test('Network app uploads use Network-owned media endpoint with WordPress response shape', () => {
    const commonApi = fs.readFileSync(path.join(repoRoot, 'src/api/common.ts'), 'utf8');
    const uploads = fs.readFileSync(
        path.join(repoRoot, '../wp-content/plugins/iarf-network/inc/activity-uploads.php'),
        'utf8',
    );
    const apiEnrichment = fs.readFileSync(
        path.join(repoRoot, '../wp-content/plugins/iarf-network/inc/api/class-api-enrichment.php'),
        'utf8',
    );
    const helpers = fs.readFileSync(
        path.join(repoRoot, '../wp-content/plugins/iarf-network/inc/helpers.php'),
        'utf8',
    );
    const derivatives = fs.readFileSync(
        path.join(
            repoRoot,
            '../wp-content/plugins/iarf-network/inc/services/class-media-derivative-service.php',
        ),
        'utf8',
    );
    const imageHelper = fs.readFileSync(
        path.join(
            repoRoot,
            '../wp-content/plugins/iarf-network/inc/services/class-network-media-image-helper.php',
        ),
        'utf8',
    );
    const meetingsService = [
        '../wp-content/plugins/iarf-network/inc/services/class-meetings-service.php',
        '../wp-content/plugins/iarf-network/inc/services/class-meeting-artifact-media-service.php',
    ]
        .map((file) => fs.readFileSync(path.join(repoRoot, file), 'utf8'))
        .join('\n');
    const meetingsController = fs.readFileSync(
        path.join(
            repoRoot,
            '../wp-content/plugins/iarf-network/inc/api/class-meetings-controller.php',
        ),
        'utf8',
    );
    const meetingsCore = fs.readFileSync(
        path.join(repoRoot, '../wp-content/plugins/iarf-network/inc/meetings-core.php'),
        'utf8',
    );

    assert.match(commonApi, /interface MediaLibraryItem/);
    assert.match(
        commonApi,
        /getMedia[\s\S]*client\.get<MediaLibraryItem\[\]>\(['"]wp\/v2\/media['"]/,
    );
    assert.match(commonApi, /updateMedia[\s\S]*wp\/v2\/media\/\$\{id\}/);
    assert.match(commonApi, /deleteMedia[\s\S]*wp\/v2\/media\/\$\{id\}/);
    // Mounted post-media-intake cases execute the real protected multipart upload route.
    assert.doesNotMatch(commonApi, /client\.post\('wp\/v2\/media',\s*formData\)/);

    assert.match(uploads, /register_rest_route\(\s*'iarf\/v1',\s*'\/media\/upload'/);
    assert.doesNotMatch(uploads, /add_filter\(\s*'upload_dir'/);
    assert.match(uploads, /IARF_Protected_Media_Ingest_Service::ingest_file/);
    assert.match(uploads, /hash_file\(\s*'sha256',\s*\$file\['tmp_name'\]\s*\)/);
    assert.match(uploads, /function iarf_create_app_media_attachment\(\s*\$request\s*\)/);
    assert.match(uploads, /function iarf_handle_app_media_upload\(\s*\$request\s*\)/);
    assert.match(uploads, /\$attach_id = iarf_create_app_media_attachment\(\s*\$request\s*\);/);
    assert.match(uploads, /WP_REST_Attachments_Controller/);
    assert.match(uploads, /\$media_request->set_param\(\s*'context',\s*'edit'\s*\)/);
    assert.match(
        uploads,
        /if\s*\(\s*\$mark_activity_pending\s*\)\s*\{[\s\S]*IARF_ACTIVITY_UPLOAD_PENDING_META/,
    );
    assert.match(uploads, /IARF_NETWORK_MEDIA_OWNER_META/);
    assert.match(uploads, /IARF_NETWORK_MEDIA_VISIBILITY_META/);
    assert.match(uploads, /IARF_NETWORK_MEDIA_USAGE_META/);
    assert.match(uploads, /iarf_network_update_attachment_media_metadata\(\s*\$attach_id/);
    assert.match(
        uploads,
        /'usage'\s*=>\s*\$mark_activity_pending\s*\?\s*'activity_pending'\s*:\s*'media_library'/,
    );
    assert.match(uploads, /'visibility'\s*=>\s*'user_private'/);
    assert.match(
        uploads,
        /iarf_network_set_activity_attachment_media_metadata\(\s*\$attachment_id,\s*\$activity_id\s*\)/,
    );
    assert.match(uploads, /function iarf_network_activity_media_context\(\s*\$activity_id\s*\)/);
    assert.match(uploads, /'group_public'/);
    assert.match(uploads, /'group_private'/);
    assert.match(
        uploads,
        /IARF_Media_Derivative_Service::queue_attachment\(\s*\$attachment_id,\s*'network_media_classified'\s*\)/,
    );
    assert.match(uploads, /WP_CLI::add_command\(\s*'iarf-network-media audit-app-media'/);
    assert.match(uploads, /function iarf_network_audit_app_media\(\s*\$args = \[\]\s*\)/);
    assert.match(
        uploads,
        /function iarf_network_query_app_media_attachment_ids\(\s*\$limit = 50,\s*\$cursor = 0\s*\)/,
    );
    assert.match(
        uploads,
        /function iarf_network_get_attachment_media_metadata\(\s*\$attachment_id\s*\)/,
    );
    assert.match(
        uploads,
        /function iarf_network_attachment_media_diff\(\s*\$attachment_id,\s*\$context\s*\)/,
    );
    assert.match(
        uploads,
        /function iarf_network_attachment_derivative_status\(\s*\$attachment_id\s*\)/,
    );
    assert.match(
        uploads,
        /function iarf_network_attachment_audit_status\(\s*\$needs_metadata_write,\s*\$derivative_status\s*\)/,
    );
    assert.match(uploads, /function iarf_network_parse_audit_filter_values\(\s*\$values\s*\)/);
    assert.match(uploads, /'attachment_id'\s*=>\s*isset\(\s*\$assoc_args\['attachment-id'\]/);
    assert.match(uploads, /'derivative_filter'\s*=>\s*\$assoc_args\['derivative-status'\]/);
    assert.match(uploads, /'_wp_attached_file'[\s\S]*'iarf-app-media\/'/);
    assert.match(uploads, /'dry_run'\s*=>\s*!\s*\$write/);
    assert.match(uploads, /'force'\s*=>\s*\$force/);
    assert.match(uploads, /'attachments_matched'\s*=>\s*0/);
    assert.match(uploads, /'attachments_current'\s*=>\s*0/);
    assert.match(uploads, /'attachments_needing_write'\s*=>\s*0/);
    assert.match(uploads, /'attachments_needing_derivative_backfill'\s*=>\s*0/);
    assert.match(uploads, /'attachments_queued_for_derivatives'\s*=>\s*0/);
    assert.match(uploads, /'status'\s*=>\s*\[\]/);
    assert.match(
        uploads,
        /IARF_Media_Derivative_Service::queue_attachment\(\s*\$attachment_id,\s*'audit_backfill'/,
    );
    assert.match(
        uploads,
        /IARF_Media_Derivative_Service::queue_attachment_for_refresh\(\s*\$attachment_id,\s*'audit_backfill_force'/,
    );
    assert.match(
        uploads,
        /IARF_Media_Derivative_Service::get_audit_payload\(\s*\$attachment_id\s*\)/,
    );
    assert.match(
        uploads,
        /IARF_Media_Derivative_Service::get_activity_attachment_fields\(\s*\$attachment_id,\s*\$url,\s*\$thumbnail\s*\)/,
    );
    assert.match(uploads, /'original_url'\s*=>/);
    assert.match(uploads, /'card_url'\s*=>/);
    assert.match(uploads, /IARF_Media_Derivative_Service::register_hooks\(\s*\)/);
    assert.doesNotMatch(helpers, /iarf_is_wp_rest_media_upload_request/);
    assert.doesNotMatch(helpers, /rest_insert_attachment/);
    assert.doesNotMatch(
        helpers,
        /iarf_is_wp_rest_media_request\(\)\s*&&\s*iarf_user_can_manage_own_app_media/,
    );

    assert.match(derivatives, /class IARF_Media_Derivative_Service/);
    assert.match(derivatives, /const PROFILE_SCHEMA_VERSION = 5/);
    assert.match(derivatives, /const META_REGISTRY = '_iarf_network_media_derivatives'/);
    assert.match(
        derivatives,
        /register_rest_route\(\s*'iarf\/v1',\s*'\/media\/\(\?P<id>\\d\+\)\/derivative\/\(\?P<profile>\[a-z0-9_-\]\+\)'/,
    );
    assert.match(derivatives, /IARF_Network_Media_Image_Helper::build_webp_profile/);
    assert.match(derivatives, /public static function get_audit_payload\(\s*\$attachment_id\s*\)/);
    assert.match(derivatives, /stale_profile_schema/);
    assert.match(derivatives, /profile-schema:.*PROFILE_SCHEMA_VERSION/);
    assert.match(derivatives, /filter_rest_attachment/);
    assert.match(derivatives, /serve_derivative_route/);
    assert.match(
        derivatives,
        /register_rest_route\(\s*'iarf\/v1',\s*'\/media\/\(\?P<id>\\d\+\)\/file'/,
    );
    assert.match(derivatives, /serve_file_route/);
    assert.doesNotMatch(derivatives, /X-Accel-Redirect/);
    assert.match(derivatives, /IARF_Media_Delivery_Service::parse_range_header/);
    assert.match(derivatives, /stream_file_range/);
    assert.match(derivatives, /build_signed_route_url/);
    assert.match(derivatives, /resolve_route_viewer_id/);
    assert.match(derivatives, /hash_equals\(\s*\$expected,\s*\$signature\s*\)/);
    assert.match(
        derivatives,
        /viewer_can_access_attachment\(\s*\$attachment_id,\s*\$viewer_id\s*\)/,
    );
    assert.match(derivatives, /\$data\['source_url'\]\s*=\s*\$file_url/);
    assert.match(derivatives, /is_protected_app_media_url/);
    assert.match(
        derivatives,
        /\$data\['media_details'\]\['sizes'\]\[\s*\$profile\s*\]\['source_url'\]\s*=\s*\$file_url/,
    );
    assert.match(uploads, /IARF_Media_Derivative_Service::get_file_url\(\s*\$attachment_id\s*\)/);
    assert.match(uploads, /function iarf_authorize_activity_inline_media_html/);
    assert.match(uploads, /WP_HTML_Tag_Processor/);
    assert.match(uploads, /function iarf_sync_activity_inline_media/);
    assert.match(uploads, /add_action\(\s*'bp_activity_after_save'/);
    assert.match(
        apiEnrichment,
        /iarf_authorize_activity_inline_media_html\(\s*\$data\['content'\]\['rendered'\]\s*\)/,
    );
    assert.match(derivatives, /iarf_can_view_group_topic/);
    assert.match(derivatives, /iarf_user_has_full_group_access/);
    assert.match(imageHelper, /class IARF_Network_Media_Image_Helper/);
    assert.match(imageHelper, /build_webp_profile/);
    assert.match(imageHelper, /normalize_crop_dimensions/);
    assert.match(imageHelper, /normalize_contain_dimensions/);
    assert.match(imageHelper, /detect_cwebp_binary/);
    assert.match(imageHelper, /convert_with_cwebp/);
    assert.match(imageHelper, /convert_with_wp_editor/);
    assert.match(meetingsCore, /IARF_GROUP_MEETINGS_DB_VERSION = '1\.1\.10'/);
    assert.match(meetingsCore, /derivative_status varchar\(20\) DEFAULT ''/);
    assert.match(meetingsCore, /derivative_registry longtext/);
    assert.match(meetingsCore, /IARF_Meetings_Service::register_artifact_media_hooks\(\)/);
    assert.match(
        meetingsController,
        /artifacts\/\(\?P<artifact_id>\\d\+\)\/preview\/\(\?P<profile>\[a-z0-9_-\]\+\)/,
    );
    assert.match(meetingsController, /public function preview_artifact/);
    assert.match(
        meetingsService,
        /WP_CLI::add_command\(\s*'iarf-network-media audit-meeting-artifacts'/,
    );
    assert.match(meetingsService, /'artifact_id'\s*=>\s*isset\(\s*\$assoc_args\['artifact-id'\]/);
    assert.match(meetingsService, /'group_id'\s*=>\s*isset\(\s*\$assoc_args\['group-id'\]/);
    assert.match(meetingsService, /'meeting_id'\s*=>\s*isset\(\s*\$assoc_args\['meeting-id'\]/);
    assert.match(meetingsService, /'status_filter'\s*=>\s*\$assoc_args\['status'\]/);
    assert.match(meetingsService, /preview_local_artifact/);
    assert.match(meetingsService, /preview_thumbnail_url/);
    assert.match(meetingsService, /preview_url/);
    assert.match(meetingsService, /artifact_preview_audit_state/);
    assert.match(meetingsService, /artifact_is_queued/);
    assert.match(meetingsService, /'stale'\s*=>\s*0/);
    assert.match(meetingsService, /IARF_Network_Media_Image_Helper::build_webp_profile/);
    assert.doesNotMatch(uploads, /iarf_platform_media_enqueue_source/);
});

test('Network group avatars use a Network-owned derivative route with group-aware access', () => {
    const loader = fs.readFileSync(
        path.join(repoRoot, '../wp-content/plugins/iarf-network/inc/class-iarf-plugin-loader.php'),
        'utf8',
    );
    const avatarService = fs.readFileSync(
        path.join(
            repoRoot,
            '../wp-content/plugins/iarf-network/inc/services/class-group-avatar-derivative-service.php',
        ),
        'utf8',
    );
    const apiEnrichment = fs.readFileSync(
        path.join(repoRoot, '../wp-content/plugins/iarf-network/inc/api/class-api-enrichment.php'),
        'utf8',
    );
    const activityService = fs.readFileSync(
        path.join(
            repoRoot,
            '../wp-content/plugins/iarf-network/inc/services/class-activity-service.php',
        ),
        'utf8',
    );
    const memberService = fs.readFileSync(
        path.join(
            repoRoot,
            '../wp-content/plugins/iarf-network/inc/services/class-member-service.php',
        ),
        'utf8',
    );
    const typesService = fs.readFileSync(
        path.join(
            repoRoot,
            '../wp-content/plugins/iarf-network/inc/services/class-types-service.php',
        ),
        'utf8',
    );
    const hierarchyService = fs.readFileSync(
        path.join(
            repoRoot,
            '../wp-content/plugins/iarf-network/inc/services/class-group-hierarchy-service.php',
        ),
        'utf8',
    );
    const plugin = fs.readFileSync(
        path.join(repoRoot, '../wp-content/plugins/iarf-network/iarf-network.php'),
        'utf8',
    );

    assert.match(loader, /IARF_Group_Avatar_Derivative_Service::register_hooks\(\s*\)/);
    assert.match(avatarService, /class IARF_Group_Avatar_Derivative_Service/);
    assert.match(avatarService, /GROUPMETA_REGISTRY = 'iarf_group_avatar_derivatives'/);
    assert.match(
        avatarService,
        /register_rest_route\(\s*'iarf\/v1',\s*'\/groups\/\(\?P<id>\\d\+\)\/avatar\/\(\?P<profile>\[a-z0-9_-\]\+\)'/,
    );
    assert.match(avatarService, /WP_CLI::add_command\(\s*'iarf-network-media audit-group-avatars'/);
    assert.match(avatarService, /IARF_Network_Media_Image_Helper::build_webp_profile/);
    assert.match(avatarService, /group_visibility\(\s*\$group_id\s*\)\s*===\s*'group_public'/);
    assert.match(avatarService, /iarf_user_has_full_group_access/);
    assert.match(
        avatarService,
        /get_group_avatar_url\(\s*\$group_id,\s*\$profile = 'thumb',\s*\$allow_lifecycle_sync = true\s*\)/,
    );
    assert.match(avatarService, /queue_group_avatar\(\s*\$group_id,\s*'requested'/);
    assert.match(avatarService, /route_url\(\s*\$group_id,\s*\$profile,\s*\$source\['path'\]\s*\)/);
    assert.match(avatarService, /'thumb'\s*=>\s*\[/);
    assert.match(avatarService, /'full'\s*=>\s*\[/);

    assert.match(
        apiEnrichment,
        /IARF_Group_Avatar_Derivative_Service::get_group_avatar_url\(\s*\$item_id,\s*\$type\s*\)/,
    );
    assert.match(
        activityService,
        /IARF_Group_Avatar_Derivative_Service::get_group_avatar_url\(\s*\$item_id,\s*\$type\s*\)/,
    );
    assert.match(
        memberService,
        /IARF_Group_Avatar_Derivative_Service::get_group_avatar_url\(\s*\$group->id,\s*'full'\s*\)/,
    );
    assert.match(
        memberService,
        /IARF_Group_Avatar_Derivative_Service::get_group_avatar_url\(\s*\$group_id,\s*'full'\s*\)/,
    );
    assert.match(
        typesService,
        /IARF_Group_Avatar_Derivative_Service::get_group_avatar_url\(\s*\$g->id,\s*'thumb'\s*\)/,
    );
    assert.match(
        hierarchyService,
        /IARF_Group_Avatar_Derivative_Service::get_group_avatar_url\(\s*\$group->id,\s*'thumb'\s*\)/,
    );
    assert.match(
        plugin,
        /IARF_Group_Avatar_Derivative_Service::get_group_avatar_url\(\s*\$gid,\s*'thumb'\s*\)/,
    );
});

test('Network app bundle is route or shortcode owned, not globally logged-in owned', () => {
    const plugin = fs.readFileSync(
        path.join(repoRoot, '../wp-content/plugins/iarf-network/iarf-network.php'),
        'utf8',
    );

    assert.match(plugin, /function iarf_network_should_enqueue_app_assets\(\)/);
    assert.match(plugin, /get_query_var\(\s*'iarf_network_app'\s*\)/);
    assert.match(plugin, /iarf_network_is_register_page\(\)/);
    assert.match(plugin, /iarf_network_current_post_has_embed_shortcode\(\)/);
    assert.match(plugin, /has_shortcode\(\s*\$post->post_content,\s*'feed'\s*\)/);
    assert.match(plugin, /has_shortcode\(\s*\$post->post_content,\s*'iarf_group'\s*\)/);
    assert.match(plugin, /has_shortcode\(\s*\$post->post_content,\s*'iarf_theme'\s*\)/);
    assert.match(
        plugin,
        /\$should_enqueue_app_assets\s*=\s*iarf_network_should_enqueue_app_assets\(\)/,
    );
    assert.match(
        plugin,
        /\$should_enqueue_shell_assets\s*=\s*iarf_network_should_enqueue_shell_assets\(\)/,
    );
    assert.match(
        plugin,
        /!\s*\$should_enqueue_app_assets\s*&&\s*!\s*\$should_enqueue_shell_assets/,
    );
    assert.match(plugin, /\$app_script_enqueued\s*=\s*false/);
    assert.match(plugin, /'index\.html'[\s\S]*'iarf-react'/);
    assert.doesNotMatch(plugin, /if\s*\(\s*!\s*\$should_enqueue_app_assets\s*\)\s*return/);
    assert.doesNotMatch(
        plugin,
        /!\s*is_user_logged_in\(\)\s*&&\s*!\s*\$is_app_page\s*&&\s*!\s*\$is_register_page/,
    );
});

test('Network full app opts into hosted external activity-card assets', () => {
    const plugin = fs.readFileSync(
        path.join(repoRoot, '../wp-content/plugins/iarf-network/iarf-network.php'),
        'utf8',
    );

    assert.match(
        plugin,
        /function iarf_network_should_load_hosted_activity_card_assets\(\s*\$should_enqueue\s*\)/,
    );
    assert.match(
        plugin,
        /return get_query_var\(\s*'iarf_network_app'\s*\)\s*&&\s*is_user_logged_in\(\);/,
    );
    assert.match(
        plugin,
        /add_filter\(\s*'community_tour_should_enqueue_buddypress_styles',\s*'iarf_network_should_load_hosted_activity_card_assets'\s*\)/,
    );
});

test('Network logged-in shell is separate from the full route app', () => {
    const plugin = fs.readFileSync(
        path.join(repoRoot, '../wp-content/plugins/iarf-network/iarf-network.php'),
        'utf8',
    );
    const vite = fs.readFileSync(path.join(repoRoot, 'vite.config.js'), 'utf8');
    const shell = fs.readFileSync(path.join(repoRoot, 'src/network-shell.tsx'), 'utf8');
    const shellCss = fs.readFileSync(path.join(repoRoot, 'src/network-shell.css'), 'utf8');
    const shellChromeCss = fs.readFileSync(
        path.join(repoRoot, 'src/styles/network-shell-chrome.css'),
        'utf8',
    );
    const shellTailwind = fs.readFileSync(path.join(repoRoot, 'tailwind.shell.config.js'), 'utf8');
    const sidebarParts = fs
        .readdirSync(path.join(repoRoot, 'src/shared/components/sidebar'))
        .map((file) => [
            file,
            fs.readFileSync(path.join(repoRoot, 'src/shared/components/sidebar', file), 'utf8'),
        ]);
    const shellSidebar = fs.readFileSync(
        path.join(repoRoot, 'src/shared/components/ShellSidebar.tsx'),
        'utf8',
    );
    const notificationActions = fs.readFileSync(
        path.join(repoRoot, 'src/shared/hooks/useNotificationActions.ts'),
        'utf8',
    );
    const shellLauncher = fs.readFileSync(
        path.join(repoRoot, 'src/features/messaging/components/QuickMessagesShellLauncherLite.tsx'),
        'utf8',
    );
    const shellHost = fs.readFileSync(
        path.join(repoRoot, 'src/features/messaging/components/QuickMessagesWidgetShellHost.tsx'),
        'utf8',
    );

    assert.match(plugin, /function iarf_network_should_enqueue_shell_assets\(\)/);
    assert.match(plugin, /is_user_logged_in\(\)/);
    assert.match(plugin, /!\s*iarf_network_is_full_app_request\(\)/);
    assert.match(plugin, /!\s*iarf_network_is_shell_opt_out_request\(\)/);
    assert.match(plugin, /['"]id['"]\s*=>\s*['"]iarf-network-shell-root['"]/);
    assert.match(plugin, /'shell\.html'[\s\S]*'iarf-network-shell'/);
    assert.match(plugin, /wp_localize_script\(\s*'iarf-network-shell'/);
    assert.match(
        plugin,
        /array\(\s*'iarf-react',\s*'iarf-network-shell',\s*'iarf-network-search',\s*'iarf-network-early'\s*\)/,
    );
    assert.match(plugin, /function iarf_network_manifest_css_files/);
    assert.match(plugin, /\$entry\['imports'\]/);
    assert.match(plugin, /iarf_network_manifest_css_files\(\s*\$manifest,\s*\$import_key/);
    assert.match(
        plugin,
        /wp_enqueue_style\(\s*\$style_handle,\s*\$dist_url\s*\.\s*\$css_file,\s*array\(\),\s*null\s*\)/,
    );
    assert.match(
        vite,
        /input:\s*\['index\.html',\s*'shell\.html',\s*'search\.html',\s*'early\.html'\]/,
    );
    assert.match(vite, /rolldownOptions:/);
    assert.match(vite, /codeSplitting:/);
    assert.match(vite, /includeDependenciesRecursively: false/);
    assert.match(vite, /name: 'react-runtime'.*react\|react-dom\|scheduler/s);
    assert.match(vite, /name: 'router'.*react-router/s);
    assert.match(vite, /name: 'query-client'.*react-query\|query-core.*axios/s);
    assert.doesNotMatch(
        vite,
        /'vendor':\s*\['react',\s*'react-dom',\s*'react-router-dom',\s*'@tanstack\/react-query',\s*'axios',\s*'socket.io-client'\]/,
    );
    assert.doesNotMatch(vite, /'shared-context':\s*\[/);
    assert.match(shell, /IARF_NETWORK_SHELL_MODE\s*=\s*true/);
    assert.match(shell, /import\s+['"]\.\/network-shell\.css['"]/);
    assert.match(shell, /import\s+['"]\.\/styles\/network-shell-chrome\.css['"]/);
    assert.match(shell, /import\s+ShellSidebar/);
    assert.match(shell, /import\s+QuickMessagesShellLauncherLite/);
    assert.match(shell, /useSidebarCounts\(/);
    assert.doesNotMatch(shell, /import\s+['"]\.\/index\.css['"]/);
    assert.doesNotMatch(shell, /tippy\.js\/dist\/tippy\.css/);
    assert.doesNotMatch(shell, /BrowserRouter/);
    assert.match(shell, /QueryClientProvider/);
    assert.match(shell, /SocketProvider/);
    assert.match(shell, /RealtimeBridge/);
    assert.match(shell, /@tanstack\/react-query/);
    assert.doesNotMatch(shell, /react-router-dom/);
    assert.match(shellCss, /@config\s+[\'"]..\/tailwind\.shell\.config\.js[\'"]/);
    // Its classes, and that they stay inside the shell: shell-styles.test.mjs.
    assert.match(shellCss, /@tailwind utilities source\(none\);/);
    assert.doesNotMatch(shellTailwind, /src\/shared\/components\/Sidebar\.tsx/);
    assert.doesNotMatch(shellTailwind, /src\/shared\/navigation\/NetworkNavLink\.tsx/);
    assert.doesNotMatch(shellTailwind, /src\/\*\*\/\*\.\{js,ts,jsx,tsx\}/);
    assert.match(shellChromeCss, /Network-owned shell chrome/);
    assert.match(shellChromeCss, /\.iarf-network\s+\.sidebar\s*{/);
    assert.match(shellChromeCss, /\.iarf-network\s+\.quick-message-launcher\s*{/);
    assert.match(shell, /<ShellSidebar drawer=\{drawer\} counts=\{counts\} \/>/);
    assert.match(shell, /<QuickMessagesShellLauncherLite\s+unreadCount=\{counts\.messages\}/);
    assert.doesNotMatch(shell, /import\s+QuickMessagesWidget/);
    assert.doesNotMatch(shell, /from ['"]\.\/App['"]/);
    // What both surfaces share stays free of the router and of the app's request client.
    for (const [file, source] of [['ShellSidebar.tsx', shellSidebar], ...sidebarParts]) {
        assert.doesNotMatch(
            source,
            /from ['"]react-router|NetworkNavLink|useLocation|useNavigate|axios|QuickMessagesWidget/,
            file,
        );
        assert.doesNotMatch(source, /import (?!type)[^;]*from ['"]@\/api['"]/, file);
    }
    assert.match(shellSidebar, /<SidebarFrame/);
    // The panels load when someone reaches for one.
    assert.match(
        sidebarParts.find(([file]) => file === 'SidebarFrame.tsx')[1],
        /lazy\([\s\S]*import\('\.\/SidebarPanel'\)|import\('\.\/SidebarPanel'\)[\s\S]*lazy\(/,
    );
    assert.match(notificationActions, /shellRestPost/);
    assert.doesNotMatch(notificationActions, /from ['"]@\/api['"]|axios/);
    assert.match(shellLauncher, /QuickMessagesWidgetShellHost/);
    assert.doesNotMatch(shellLauncher, /@tanstack\/react-query|@\/api|axios/);
    assert.doesNotMatch(shellHost, /QueryClientProvider|new QueryClient/);
    assert.match(shellHost, /QuickMessagesWidget/);
});

test('Network Pandatask-owned routes use document navigation boundaries', () => {
    const helper = fs.readFileSync(
        path.join(repoRoot, 'src/shared/navigation/NetworkNavLink.tsx'),
        'utf8',
    );
    const policy = fs.readFileSync(
        path.join(repoRoot, 'src/shared/navigation/networkNavPolicy.ts'),
        'utf8',
    );
    const sidebar = fs.readFileSync(
        path.join(repoRoot, 'src/shared/components/Sidebar.tsx'),
        'utf8',
    );
    const memberView = fs.readFileSync(
        path.join(repoRoot, 'src/features/directory/pages/MemberView.tsx'),
        'utf8',
    );
    const memberTabs = fs.readFileSync(
        path.join(repoRoot, 'src/features/directory/profile/memberTabs.ts'),
        'utf8',
    );
    const groupView = fs.readFileSync(
        path.join(repoRoot, 'src/features/groups/pages/GroupView.tsx'),
        'utf8',
    );
    const responsiveNavigation = fs.readFileSync(
        path.join(repoRoot, 'src/shared/components/ResponsiveNavigationMenu.tsx'),
        'utf8',
    );

    assert.match(policy, /export const isPandataskOwnedRoute/);
    assert.match(
        policy,
        /\/\(\?:groups\|members\)\/\[\^\/\]\+\/\(\?:tasks\|bug-tracker\|work-logs\)/,
    );
    assert.match(policy, /isPandataskOwnedRoute\(to\)/);
    assert.match(policy, /isWithinAppRoot\(current\)\s*!==\s*isWithinAppRoot\(targetPathname\)/);
    assert.match(policy, /window\.IARF_NETWORK_SHELL_MODE/);
    assert.match(helper, /shouldUseDocumentNavigation\(to,\s*location\.pathname\)/);
    assert.match(helper, /<a href=\{toDocumentHref\(to\)\}/);
    assert.match(helper, /<NavLink to=\{to\}/);

    assert.match(sidebar, /shouldUseDocumentNavigation\(to, pathname\)/);
    assert.match(sidebar, /href=\{toDocumentHref\(to\)\}/);
    assert.match(memberView, /import \{ shouldUseDocumentNavigation \}/);
    assert.match(
        memberTabs,
        /id: 'tasks',\s*label: __\('Tasks', 'iarf-network'\),\s*href: `\$\{memberRoot\}\/tasks`/,
    );
    assert.match(
        memberView,
        /shouldUseDocumentNavigation\(item\.href,\s*location\.pathname\)\)\s*return;[\s\S]*event\.preventDefault\(\);[\s\S]*navigate\(item\.href\)/,
    );
    assert.match(groupView, /import \{ shouldUseDocumentNavigation \}/);
    assert.match(
        groupView,
        /shouldUseDocumentNavigation\(item\.href,\s*location\.pathname\)\s*\)\s*return;[\s\S]*event\.preventDefault\(\);[\s\S]*navigate\(item\.href\)/,
    );
    assert.match(responsiveNavigation, /<a\s+href=\{toDocumentHref\(item\.href\)\}/);
    assert.match(responsiveNavigation, /if \(!isPlainPrimaryActivation\(event\)\) return;/);
});

test('Network upload-only HEIC conversion is lazily imported', () => {
    for (const file of ['common.ts', 'groups.ts']) {
        const source = fs.readFileSync(path.join(repoRoot, 'src/api', file), 'utf8');

        assert.doesNotMatch(
            source,
            /import\s+\{\s*convertHeicToJpeg\s*\}\s+from\s+['"]@\/shared\/utils\/heic['"]/,
        );
        assert.match(source, /await\s+import\(['"]@\/shared\/utils\/heic['"]\)/);
    }
    // The profile's photo and cover pages import the small helper; the decoder itself stays apart.
    const helper = fs.readFileSync(path.join(repoRoot, 'src/shared/utils/heic.ts'), 'utf8');
    assert.match(helper, /await\s+import\('heic2any'\)/);
    assert.doesNotMatch(helper, /from\s+['"]heic2any['"]/);
});

test('Network deployment package includes the reviewed runtime policy manifest', () => {
    const buildZip = fs.readFileSync(path.join(repoRoot, 'build-zip.js'), 'utf8');
    const policyManifest = path.resolve(
        repoRoot,
        '../wp-content/plugins/iarf-network/config/route-policy-inventory.json',
    );

    assert.ok(fs.existsSync(policyManifest), 'the reviewed route policy manifest must exist');
    assert.match(buildZip, /const packageSources = \[[\s\S]*['"]config['"]/);
    assert.match(buildZip, /source:\s*\[packageFolder\]/);
    assert.match(buildZip, /path\.basename\(candidate\) !== ['"]node_modules['"]/);
});

test('the package ships the calendar build but not its source tree or lock file', () => {
    assert.equal(isUnshippedCalendarSource('inc/modules/events/calendar/src'), true);
    assert.equal(isUnshippedCalendarSource('inc/modules/events/calendar\\src\\js\\main.js'), true);
    assert.equal(isUnshippedCalendarSource('inc/modules/events/calendar/package-lock.json'), true);
    assert.equal(isUnshippedCalendarSource('inc/modules/events/calendar/build/main.js'), false);
    assert.equal(isUnshippedCalendarSource('inc/modules/events/calendar/assets/css/x.css'), false);
    assert.equal(isUnshippedCalendarSource('inc/modules/events/calendar/package.json'), false);
    assert.equal(isUnshippedCalendarSource('inc/modules/events/calendar-tools/src/x.js'), false);
});

test('package admission preserves vendor runtime namespaces and rejects embedded test suites', () => {
    assert.equal(
        isFirstPartyTestArtifact('vendor/monolog/monolog/src/Monolog/Test/TestCase.php'),
        false,
    );
    assert.equal(isFirstPartyTestArtifact('inc/modules/events/calendar/calendar.php'), false);
    assert.equal(isFirstPartyTestArtifact('inc/modules/events/calendar/tests/'), true);
    assert.equal(isFirstPartyTestArtifact('inc/modules/events/calendar/contract.test.mjs'), true);

    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'iarf-test-archive-'));
    try {
        const entry = 'inc/modules/events/calendar/tests/contract.test.mjs';
        fs.mkdirSync(path.dirname(path.join(directory, entry)), { recursive: true });
        fs.writeFileSync(path.join(directory, entry), 'export {};\n');
        const archive = path.join(directory, 'fixture.zip');
        execFileSync('zip', ['-q', archive, entry], { cwd: directory });
        assert.throws(
            () => verifyPortablePackageContents(archive, directory),
            /First-party test artifact/,
        );
    } finally {
        fs.rmSync(directory, { recursive: true, force: true });
    }
});

test('meeting creation policy inventories publication and notification controls', () => {
    const meetingCreate = routeInventory.routes.find(
        (entry) =>
            entry.callback === 'IARF_Meetings_Controller::create_meeting' &&
            entry.methods.length === 1 &&
            entry.methods[0] === 'POST',
    );

    assert.ok(meetingCreate, 'the meeting-create route must be inventoried');
    assert.equal(meetingCreate.auth_class, 'relationship');
    assert.equal(meetingCreate.permission_model, 'resource');
    assert.deepEqual(meetingCreate.resource, { type: 'group', resolver: 'group:id', scope: '' });
    assert.equal(meetingCreate.action, 'create');
    assert.equal(meetingCreate.cache_policy, 'no-store');
    assert.equal(meetingCreate.rate_policy, 'relationship-write');
    assert.equal(meetingCreate.schema.source, 'registered_args');
    assert.deepEqual(meetingCreate.schema.request.publish_activity, {
        required: false,
        type: 'boolean',
    });
    assert.deepEqual(meetingCreate.schema.request.send_notifications, {
        required: false,
        type: 'boolean',
    });
});

test('Network declares the Redis publisher runtime used by signed socket events', () => {
    const composer = JSON.parse(
        fs.readFileSync(
            path.join(repoRoot, '../wp-content/plugins/iarf-network/composer.json'),
            'utf8',
        ),
    );

    assert.match(
        composer.require?.['predis/predis'] ?? '',
        /^\^3\./,
        'Predis must be a locked plugin dependency instead of an undeclared host assumption',
    );
});

test('Themed activity posts include topic metadata for the topic index', () => {
    const postModal = fs.readFileSync(
        path.join(repoRoot, 'src/shared/components/PostUpdateModal.tsx'),
        'utf8',
    );
    const activityFeed = fs.readFileSync(
        path.join(repoRoot, 'src/features/activity/pages/ActivityFeed.tsx'),
        'utf8',
    );

    assert.match(
        postModal,
        /const\s+requiresTopicTitle\s*=[\s\S]*hideThemeSelector\s*\|\|\s*Boolean\(selectedTheme\)/,
    );
    assert.match(postModal, /register\('title',\s*\{[\s\S]*validate:/);
    assert.match(postModal, /Topic title is required for posts in a theme\./);
    assert.match(postModal, /let\s+linkTopicTitle\s*=\s*topicTitle/);
    assert.match(postModal, /requiresTopicTitle\s*\?\s*cardTitle\s*:\s*''/);
    assert.match(activityFeed, /hideThemeSelector=\{viewState === 'topics'\}/);
});
