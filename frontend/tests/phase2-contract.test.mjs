import test from 'node:test';
import { searchTour } from '../src/utils/tourSearch.js';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const wpRoot = path.resolve(repoRoot, '..', 'wp', 'community-tour');

test('Community Tours host exposes IARF-aware app tokens', () => {
	const css = fs.readFileSync(path.join(repoRoot, 'src/style.css'), 'utf8');

	assert.match(css, /--community-tour-color-primary:\s*var\(--iarf-color-primary/);
	assert.match(css, /--community-tour-font-body:\s*var\(--iarf-font-body/);
});

test('Community Tours fullscreen template has a stable root class', () => {
	const template = fs.readFileSync(path.join(wpRoot, 'templates/tour-fullscreen.php'), 'utf8');
	const plugin = fs.readFileSync(path.join(wpRoot, 'community-tour.php'), 'utf8');
	const main = fs.readFileSync(path.join(repoRoot, 'src/main.jsx'), 'utf8');
	const css = fs.readFileSync(path.join(repoRoot, 'src/style.css'), 'utf8');

	assert.match(template, /class="community-tour-root iarf-app iarf-app--community-tour"/);
	assert.match(template, /data-ct-render-mode="light"/);
	assert.match(template, /data-iarf-product="community-tour"/);
	assert.match(template, /data-iarf-app="community-tour"/);
	assert.match(template, /data-iarf-product-kind="react-light"/);
	assert.match(plugin, /id="community-tour-root" class="iarf-app iarf-app--community-tour"/);
	assert.match(plugin, /id="community-tour-directory-root" class="iarf-app iarf-app--community-tour"/);
	assert.match(plugin, /id="community-tour-docs-root" class="iarf-app iarf-app--community-tour"/);
	assert.match(main, /data-ct-render-mode/);
	assert.match(main, /renderMode\s*!==\s*'light'/);
	assert.match(main, /applyCommunityTourBoundary\(rootElement/);
	assert.match(main, /mountPoint\.className\s*=\s*'community-tour-root iarf-app iarf-app--community-tour'/);
	assert.match(css, /\.community-tour-root\[data-ct-render-mode="light"\]/);
	assert.match(css, /\.community-tour-root\s+:where\(h1,\s*h2,\s*h3,\s*h4,\s*h5,\s*h6/);
});

test('Community Tours uses Lucide helpers instead of external icon assets', () => {
	const packageJson = JSON.parse(fs.readFileSync(path.join(repoRoot, 'package.json'), 'utf8'));
	const source = fs.readFileSync(path.join(wpRoot, 'includes/class-community-tour-buddypress.php'), 'utf8');
	const template = fs.readFileSync(path.join(wpRoot, 'templates/tour-fullscreen.php'), 'utf8');
	const css = fs.readFileSync(path.join(repoRoot, 'src/style.css'), 'utf8');
	const iconComponent = fs.readFileSync(path.join(repoRoot, 'src/components/Icon.jsx'), 'utf8');
	const iconSvg = fs.readFileSync(path.join(repoRoot, 'src/utils/iconSvg.js'), 'utf8');

	assert.equal(packageJson.dependencies['@fortawesome/fontawesome-free'], undefined);
  assert.match(packageJson.dependencies['lucide-react'], /^\^?1\./);
	assert.doesNotMatch(source, /font-awesome|fontawesome|fortawesome/i);
	assert.doesNotMatch(template, /font-awesome|fontawesome|fortawesome/i);
	assert.doesNotMatch(css, /local-icon-glyph/);
	assert.match(iconComponent, /lucide-react/);
	assert.match(iconSvg, /function iconSvg/);
});

test('Community Tours gates BuddyPress card CSS to activity render surfaces', () => {
	const source = fs.readFileSync(path.join(wpRoot, 'includes/class-community-tour-buddypress.php'), 'utf8');

	assert.match(source, /function register_styles\(\)/);
	assert.match(source, /wp_register_style\(\s*'community-tour-bp'/);
	assert.match(source, /function should_enqueue_styles\(\)/);
	assert.match(source, /bp_is_activity_component\(\)/);
	assert.match(source, /bp_is_current_component\(\s*'activity'\s*\)/);
	assert.match(source, /\[community-tour-story/);
	assert.match(source, /apply_filters\(\s*'community_tour_should_enqueue_buddypress_styles'/);
	assert.match(source, /enqueue_styles[\s\S]*if\s*\(\s*!\s*\$this->should_enqueue_styles\(\)\s*\)\s*{[\s\S]*return;[\s\S]*wp_enqueue_style\(\s*'community-tour-bp'\s*\);/);
	assert.match(source, /render_activity_card[\s\S]*wp_enqueue_style\(\s*'community-tour-bp'\s*\);/);
	assert.doesNotMatch(source, /Unconditionally load the activity card CSS/);
});

test('Community Tours media audit keeps protected and non-public tour media out of public writes', () => {
	const plugin = fs.readFileSync(path.join(wpRoot, 'community-tour.php'), 'utf8');
	const audit = fs.readFileSync(path.join(wpRoot, 'includes/services/class-media-audit-service.php'), 'utf8');
	const docsDerivativeService = fs.readFileSync(path.join(wpRoot, 'includes/services/class-docs-media-derivative-service.php'), 'utf8');

	assert.match(plugin, /includes\/services\/class-media-audit-service\.php/);
	assert.match(plugin, /includes\/services\/class-docs-media-derivative-service\.php/);
	assert.match(audit, /class Community_Tour_Media_Audit_Service/);
	assert.match(audit, /WP_CLI::add_command\(\s*'community-tour audit-media'/);
	assert.match(audit, /'dry_run'\s*=>\s*!\s*\$write/);
	assert.match(audit, /Community_Tour_Docs_Media_Derivative_Service::scan_and_queue_media/);
	assert.match(audit, /docs_media_needing_derivative_backfill/);
	assert.match(audit, /docs_media_unsupported_or_video/);
	assert.match(docsDerivativeService, /WP_CLI::add_command\(\s*'community-tour process-docs-media'/);
	assert.match(docsDerivativeService, /scan_and_queue_media/);
	assert.match(docsDerivativeService, /process_queue/);
	assert.match(docsDerivativeService, /convert_with_cwebp/);
});

test('Community Tours owns a queued derivative pipeline for local images', () => {
	const plugin = fs.readFileSync(path.join(wpRoot, 'community-tour.php'), 'utf8');
	const source = fs.readFileSync(path.join(wpRoot, 'includes/class-community-tour-buddypress.php'), 'utf8');
	const uploadController = fs.readFileSync(path.join(wpRoot, 'includes/controllers/class-upload-controller.php'), 'utf8');
	const uploadService = fs.readFileSync(path.join(wpRoot, 'includes/services/class-upload-service.php'), 'utf8');
	const mediaTransformService = fs.readFileSync(path.join(wpRoot, 'includes/services/class-media-transform-service.php'), 'utf8');
	const derivativeService = fs.readFileSync(path.join(wpRoot, 'includes/services/class-media-derivative-service.php'), 'utf8');
	const imageConversionService = fs.readFileSync(path.join(wpRoot, 'includes/services/class-image-conversion-service.php'), 'utf8');
	const signedMediaService = fs.readFileSync(path.join(wpRoot, 'includes/services/class-signed-media-url-service.php'), 'utf8');
	const docsService = fs.readFileSync(path.join(wpRoot, 'includes/services/class-docs-service.php'), 'utf8');
	const docsMediaService = fs.readFileSync(path.join(wpRoot, 'includes/services/class-docs-media-service.php'), 'utf8');
	const docsDerivativeService = fs.readFileSync(path.join(wpRoot, 'includes/services/class-docs-media-derivative-service.php'), 'utf8');
	const storyService = fs.readFileSync(path.join(wpRoot, 'includes/services/class-story-service.php'), 'utf8');
	const stopService = fs.readFileSync(path.join(wpRoot, 'includes/services/class-stop-service.php'), 'utf8');
	const storyController = fs.readFileSync(path.join(wpRoot, 'includes/controllers/class-story-controller.php'), 'utf8');
	const storyMediaService = fs.readFileSync(path.join(wpRoot, 'includes/services/class-story-media-service.php'), 'utf8');
	const stopController = fs.readFileSync(path.join(wpRoot, 'includes/controllers/class-stop-controller.php'), 'utf8');
	const tourController = fs.readFileSync(path.join(wpRoot, 'includes/controllers/class-tour-controller.php'), 'utf8');
	const tourService = fs.readFileSync(path.join(wpRoot, 'includes/services/class-tour-service.php'), 'utf8');
	const mediaUtils = fs.readFileSync(path.join(repoRoot, 'src/utils/mediaUtils.js'), 'utf8');
	const docsPage = fs.readFileSync(path.join(repoRoot, 'src/components/docs/DocumentationPage.jsx'), 'utf8');
	const docsEditor = fs.readFileSync(path.join(repoRoot, 'src/components/admin/DocsEditor.jsx'), 'utf8');
	const storySlideshow = fs.readFileSync(path.join(repoRoot, 'src/components/StorySlideshow.jsx'), 'utf8');
	const timeline = fs.readFileSync(path.join(repoRoot, 'src/components/Timeline.jsx'), 'utf8');
	const stopMapCard = fs.readFileSync(path.join(repoRoot, 'src/features/map/StopMapCard.jsx'), 'utf8');
	const tourItineraryPanel = fs.readFileSync(path.join(repoRoot, 'src/components/tour/TourItineraryPanel.jsx'), 'utf8');
	const tourContext = fs.readFileSync(path.join(repoRoot, 'src/context/TourContext.jsx'), 'utf8');

	assert.match(plugin, /includes\/services\/class-media-derivative-service\.php/);
	assert.match(plugin, /includes\/services\/class-docs-media-derivative-service\.php/);
	assert.match(plugin, /Community_Tour_Docs_Media_Derivative_Service::register_hooks/);
	assert.match(plugin, /Community_Tour_Docs_Media_Derivative_Service::clear_scheduled_jobs/);
	assert.match(plugin, /Community_Tour_Media_Derivative_Service::register_hooks/);
	assert.match(plugin, /Community_Tour_Media_Derivative_Service::clear_scheduled_jobs/);

	assert.match(derivativeService, /class Community_Tour_Media_Derivative_Service/);
	assert.match(derivativeService, /WP_CLI::add_command\(\s*'community-tour process-media'/);
	assert.match(derivativeService, /queue_media_by_id/);
	assert.match(derivativeService, /process_queue/);
	assert.match(derivativeService, /serve_derivative/);
	assert.match(derivativeService, /class-image-conversion-service\.php/);
	assert.match(imageConversionService, /class Community_Tour_Image_Conversion_Service/);
	assert.match(imageConversionService, /convert_with_cwebp/);
	assert.match(derivativeService, /is_media_referenced_by_tour/);
	assert.match(derivativeService, /Community_Tour_Signed_Media_URL::add_signature/);
	assert.match(derivativeService, /'media:'\s*\.\s*\$media_id/);
	assert.match(signedMediaService, /hash_hmac\(\s*'sha256'/);
	assert.match(signedMediaService, /hash_equals\(\s*\$expected,\s*\$provided\s*\)/);
	assert.doesNotMatch(signedMediaService, /share_token/);
	assert.match(derivativeService, /class-media-reference-service\.php/);
	assert.doesNotMatch(derivativeService, /\$is_public\s*&&\s*!\s*empty\(\s*\$profiles\[\s*\$profile\s*\]\['url'\]\s*\)/);
	assert.match(docsDerivativeService, /class Community_Tour_Docs_Media_Derivative_Service/);
	assert.match(docsDerivativeService, /const CRON_HOOK = 'community_tour_process_docs_media_derivatives'/);
	assert.match(docsDerivativeService, /WP_CLI::add_command\(\s*'community-tour process-docs-media'/);
	assert.match(docsDerivativeService, /queue_media_by_id/);
	assert.match(docsDerivativeService, /maybe_queue_media_item/);
	assert.match(docsDerivativeService, /scan_and_queue_media/);
	assert.match(docsDerivativeService, /process_queue/);
	assert.match(docsDerivativeService, /convert_with_cwebp/);

	assert.match(uploadController, /\/media\/\(\?P<id>\\d\+\)\/derivative\/\(\?P<profile>\[a-z0-9_-\]\+\)/);
	assert.match(uploadController, /get_media_derivative/);
	assert.match(uploadController, /Community_Tour_Media_Derivative_Service::serve_derivative/);
	assert.match(tourController, /prepare_tour_media_for_response/);
	assert.match(tourController, /prepare_itinerary_media_for_response/);
	assert.match(tourController, /public function get_tour_itinerary[\s\S]*?\$itinerary\s*=\s*\$this->service->get_tour_itinerary/);
	assert.match(tourController, /public function get_tour_itinerary[\s\S]*?\$filtered\s*=\s*\$this->prepare_itinerary_media_for_response/);

	assert.match(mediaTransformService, /Community_Tour_Media_Derivative_Service::queue_media_by_id/);
	assert.match(uploadService, /public function enrich_media_items_for_response\(\s*\$media_items,\s*\$request = null,\s*\$access_tour_id = 0\s*\)/);
	assert.match(uploadService, /public function normalize_image_url_list_for_response\(\s*\$image_urls,\s*\$request = null,\s*\$access_tour_id = 0\s*\)/);
	assert.match(uploadService, /public function get_preferred_image_url_list_for_response\(\s*\$image_urls,\s*\$profile = 'large',\s*\$request = null,\s*\$access_tour_id = 0\s*\)/);
	assert.match(uploadService, /public function canonicalize_source_url\(\s*\$file_url\s*\)/);
	assert.match(uploadService, /public function canonicalize_image_url_list\(\s*\$image_urls,\s*\$expected_tour_id = 0,\s*\$trusted = false\s*\)/);
	assert.doesNotMatch(mediaTransformService, /finalize_media_file[\s\S]*create_image_variants/);
	assert.match(source, /require_once plugin_dir_path\(\s*__FILE__\s*\)\s*\.\s*'services\/class-upload-service\.php'/);
	assert.match(source, /private static function get_upload_service\(\)/);
	assert.match(source, /private static function get_preferred_media_url\(\s*\$media_items,\s*\$profile = 'card'\s*\)/);
	assert.match(source, /card_url', 'large_url', 'thumb_url', 'hero_url', 'url'/);

	assert.match(storyService, /get_upload_service\(\)/);
	assert.match(storyService, /enrich_media_items_for_response\(\s*\$row\['media'\],\s*\$request,\s*\(int\)\s*\$row\['tour_id'\]\s*\)/);
	assert.match(storyService, /get_preferred_image_url_list_for_response\(\s*\$row\['photo_url'\],\s*'large',\s*\$request,\s*\(int\)\s*\$row\['tour_id'\]\s*\)/);
	assert.match(stopService, /enrich_media_items_for_response\(\s*\$media,\s*\$request,\s*\$tour_id\s*\)/);
	assert.match(stopService, /normalize_image_url_list_for_response\(\s*\$row\['image_url'\],\s*\$request,\s*\$tour_id\s*\)/);
	assert.match(stopService, /get_preferred_image_url_list_for_response\(\s*\$row\['image_url'\],\s*'hero',\s*\$request,\s*\$tour_id\s*\)/);
	assert.match(stopService, /'cover_media'\s*=>\s*\$cover_media/);

	assert.match(storyMediaService, /'media_id'\s*=>\s*isset\(\s*\$normalized_media\['media_id'\]/);
	assert.match(storyController, /get_tour_stories\(\s*\$tour_id,\s*\$request,\s*\$access\b/);
	assert.match(stopController, /get_tour_stops\(\s*\$tour_id,\s*\$request,\s*self::MAX_READ_PER_PAGE\s*\)/);
	assert.match(tourService, /require_once plugin_dir_path\(\s*__FILE__\s*\)\s*\.\s*'class-upload-service\.php'/);
	assert.match(docsMediaService, /Community_Tour_Docs_Media_Derivative_Service::enrich_media_item/);
	assert.match(docsMediaService, /Community_Tour_Docs_Media_Derivative_Service::maybe_queue_media_item/);
	assert.match(docsMediaService, /Community_Tour_Docs_Media_Derivative_Service::cleanup_media_item/);
	assert.match(docsMediaService, /unset\(\s*\$item\['derivative_registry'\],\s*\$item\['storage_key'\]\s*\)/);
	assert.match(docsPage, /item\?\.large_url \|\| item\?\.hero_url \|\| item\?\.file_url/);
	assert.match(docsEditor, /getDocsImagePreviewUrl/);
	assert.match(docsEditor, /getDocsImageAnnotatorUrl/);
	assert.match(docsEditor, /slot\?\.card_url \|\| slot\?\.thumb_url \|\| slot\?\.large_url \|\| slot\?\.file_url/);

	assert.match(mediaUtils, /stop\.cover_media/);
	assert.match(mediaUtils, /export const getStopPrimaryImageUrl/);
	assert.match(mediaUtils, /item\.card_url/);
	assert.match(mediaUtils, /item\.hero_url/);
	assert.match(storySlideshow, /getStopPrimaryImageUrl\(/);
	assert.match(timeline, /getStopPrimaryImageUrl\(/);
	assert.match(stopMapCard, /getStopPrimaryImageUrl\(/);
	assert.match(tourItineraryPanel, /getStopPrimaryImageUrl\(/);
	assert.match(tourContext, /getUniqueStopImageUrls\(/);
	const found = searchTour('temple', [{ id: 1, title: 'Temple', image_url: 'https://example.test/full.jpg', cover_media: [{ url: 'https://example.test/full.jpg', thumb_url: 'https://example.test/small.jpg' }] }], [], []);
	assert.equal(found.stops[0].image, 'https://example.test/small.jpg');
});

test('Community Tours cleanup preserves app-owned derivative families', () => {
	const plugin = fs.readFileSync(path.join(wpRoot, 'community-tour.php'), 'utf8');

	assert.match(plugin, /CLEANUP_MEDIA_BATCH\s*=\s*25/);
	assert.match(plugin, /WHERE id > %d[\s\S]*AND tour_id = 0[\s\S]*LIMIT %d/);
	assert.match(plugin, /is_media_family_referenced\(\s*\$row,\s*\$family\['urls'\],\s*\$deadline\s*\)/);
	assert.match(plugin, /collect_media_family_members\(\s*\$row,\s*\$upload_dir\s*\)/);
	assert.match(plugin, /array\(\s*'thumb',\s*'card',\s*'large',\s*'hero'\s*\)/);
	assert.match(plugin, /isset\(\s*\$metadata\['derivatives'\]\['profiles'\]\s*\)/);
	assert.match(plugin, /isset\(\s*\$metadata\['derivatives'\]\['legacy_variants'\]\s*\)/);
});
