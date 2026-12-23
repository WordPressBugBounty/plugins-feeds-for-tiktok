<?php

namespace SmashBalloon\TikTokFeeds\Common\Customizer;

use Smashballoon\Customizer\V3\EmbedTargets;
use Smashballoon\Customizer\V3\Feed_Builder;
use SmashBalloon\TikTokFeeds\Common\Container;
use SmashBalloon\TikTokFeeds\Common\FeedSettings;
use SmashBalloon\TikTokFeeds\Common\Feed;
use SmashBalloon\TikTokFeeds\Common\FeedCache;
use SmashBalloon\TikTokFeeds\Common\Services\SettingsManagerService;
use SmashBalloon\TikTokFeeds\Common\Utils;
use SmashBalloon\TikTokFeeds\Common\Abilities\SBTT_Edition;
use SmashBalloon\TikTokFeeds\Common\AuthorizationStatusCheck;

/**
 * Feed Builder
 */
class FeedBuilder extends Feed_Builder
{
	/**
	 * Settings Menu Info
	 *
	 * @var array
	 * @since 1.0
	 */
	protected $menu;

	/**
	 *  Customizer Tabs Path
	 *
	 * @var string
	 * @since 1.0
	 */
	protected $tabs_path;

	/**
	 *  Customizer Tabs NameSpace
	 *
	 * @var string
	 * @since 1.0
	 */
	protected $tabs_namespace;

	/**
	 *  MEnu Slug
	 *
	 * @var string
	 * @since 1.0
	 */
	protected $builder_menu_slug;

	/**
	 * Plugin Status
	 *
	 * @var AuthorizationStatusCheck
	 * @since 1.0
	 */
	protected $plugin_status;

	/**
	 * Settings Manager Service
	 *
	 * @var SettingsManagerService
	 * @since 1.0
	 */
	protected $global_settings;

	/**
	 * Constructor
	 */
	public function __construct()
	{
		$this->menu = [
			'parent_menu_slug' => SBTT_MENU_SLUG,
			'page_title'       => "TikTok Feeds",
			'menu_title'       => "All Feeds",
			'menu_slug'        => SBTT_MENU_SLUG,
		];

		$this->tabs_path         = SBTT_CUSTOMIZER_TABS_PATH;
		$this->tabs_namespace    = SBTT_CUSTOMIZER_TABS_NAMESPACE;
		$this->builder_menu_slug = SBTT_MENU_SLUG;

		$this->plugin_status   = new AuthorizationStatusCheck();
		$this->global_settings = Container::get_instance()->get(SettingsManagerService::class);
	}

	/**
	 * sb-customizer enqueues the builder bundle with no version (so ?ver= is the
	 * WordPress version). Version it by file so an upgrade never pairs new PHP
	 * with a cached older bundle.
	 *
	 * @return void
	 */
	public function builder_enqueue_admin_scripts()
	{
		parent::builder_enqueue_admin_scripts();
		// The sb-customizer v3 bundle always says "Items" after the count ("1 Items"). Say "Item" for one,
		// as the other plugins do. ponytail: DOM patch of the bundle's label; drop it once sb-customizer v3 has the singular.
		wp_add_inline_script(
			'sb-customizer-app',
			'(function(o,m){new MutationObserver(function(){document.querySelectorAll(".sb-feedslist-pagination .sb-text-tiny").forEach(function(s){var n=s.firstChild,l=s.lastChild,w;if(n&&n!==l&&3===l.nodeType){w="1"===n.nodeValue.trim()?o:m;if(l.nodeValue!==w){l.nodeValue=w;}}});}).observe(document.documentElement,{childList:true,subtree:true,characterData:true});})('
			. wp_json_encode(__('Item', 'feeds-for-tiktok')) . ',' . wp_json_encode(__('Items', 'feeds-for-tiktok')) . ');'
		);

		$dir = SBTT_COMMON_ASSETS_DIR . 'sb-customizer/build/static/';
		foreach ([[wp_scripts(), 'sb-customizer-app', 'js/main.js'], [wp_styles(), 'sb-customizer-style', 'css/main.css']] as [$deps, $handle, $file]) {
			if (isset($deps->registered[$handle]) && is_file($dir . $file)) {
				$deps->registered[$handle]->ver = SBTTVER . '.' . filemtime($dir . $file);
			}
		}
	}

	/**
	 * Get localization data for the builder
	 *
	 * @return array
	 *
	 * @since 1.0
	 */
	public function customBuilderData()
	{
		$builder_data = [
			'nonce'          => wp_create_nonce('sbtt-admin'),
			'assetsURL'      => SBTT_COMMON_ASSETS,
			'feedsList'      => Utils::get_feeds_list(),
			'feedsCount'     => Utils::get_feeds_count(),
			'sourcesList'    => Utils::get_sources_list(),
			'connectionURLs' => sbtt_get_tiktok_connection_urls(),
			'pluginSettings' => $this->global_settings->get_global_settings(),
			'pluginStatus'   => $this->plugin_status->get_statuses(),
			'feedTypes'      => $this->getFeedtypesList(),
			'isPro'          => Utils::sbtt_is_pro(),
			'isSocialWallActive' => Utils::is_sb_plugin_active('social-wall'),
			'socialWallLinks'    => Utils::get_social_wall_links(),
			'themeSupportsWidgets' => current_theme_supports('widgets'),
			'embedTargets'   => EmbedTargets::get(sbtt_get_cap()),
			'embedContract'  => [
				'feedShortcode' => str_replace('=0]', '=%s]', SBTT_Edition::shortcode(0)),
				'feedWizardArg' => 'sbtt_wizard',
				'blockTitle'    => __('TikTok Feed', 'feeds-for-tiktok'),
			],
			'aboutPageUrl' => admin_url('admin.php?page=sb-support'), // About Us is retired, Support holds the plugin list
			'tieredFeatures' => Utils::get_tiered_features_list(),
			'upsellContent' => Utils::get_upsell_modal_content(),
			'upsellSidebarCards' => Utils::get_sidebar_upsell_cards(),
			'adminNoticeContent' => apply_filters('sbtt_admin_notices_filter', 1),
		];

		$newly_retrieved_source_connection_data = Utils::maybe_source_connection_data();
		if ($newly_retrieved_source_connection_data) {
			$builder_data['newSourceData'] = $newly_retrieved_source_connection_data;
		}

		// Settings "Add source" / "Reconnect" (sb-common) land here with connect_source=1: start the
		// connect flow like the old Settings page's Add Source did (same POST as the customizer's AddSourceModal).
		// At the Free account limit no OAuth starts: the feed list shows the limit-reached notice with its upgrade link
		// and a link back to Settings.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$limit_notice = isset($_GET['connect_source']) && $_GET['connect_source'] === '1' ? \SmashBalloon\TikTokFeeds\Common\Abilities\Services\SBTT_Source_Service::connect_limit_notice() : null;
		if ($limit_notice) {
			$builder_data['adminNoticeContent'] = $limit_notice . (string) $builder_data['adminNoticeContent'];
		} elseif ($limit_notice === '') {
			// Fields are built server-side with the Settings variant (the admin returns to Settings, like the
			// old Add Source), so no dependency on the customizer global. The relay reads `state`, not
			// `stateURL` (SMASH-3207): sbtt_get_tiktok_connect_request_fields() sends the right names.
			$connect_fields = sbtt_get_tiktok_connect_request_fields(true);
			$connect_page   = SBTT_CONNECT_URL;
			$texts = [
				'title'  => __('Connect a TikTok account', 'feeds-for-tiktok'),
				'text'   => __('You will be taken to TikTok to approve the connection.', 'feeds-for-tiktok'),
				'go'     => __('Continue to TikTok', 'feeds-for-tiktok'),
				'cancel' => __('Cancel', 'feeds-for-tiktok'),
				'back'   => admin_url('admin.php?page=sbtt-settings'),
			];
			add_action('admin_print_footer_scripts', function () use ($connect_fields, $connect_page, $texts) {
				$script = "(function(){var p=" . wp_json_encode($connect_fields, JSON_HEX_TAG | JSON_HEX_AMP) . ";"
					. "var f=document.createElement('form');f.method='POST';f.action=" . wp_json_encode($connect_page, JSON_HEX_TAG | JSON_HEX_AMP) . ";"
					. "Object.keys(p).forEach(function(k){var i=document.createElement('input');i.type='hidden';i.name=k;i.value=p[k];f.appendChild(i);});"
					. "document.body.appendChild(f);"
					. "if(window.history&&history.replaceState){var u=new URL(window.location.href);u.searchParams.delete('connect_source');history.replaceState(null,'',u.toString());}"
					// A link alone must not start OAuth: the admin confirms first, in a styled in-page dialog (not the
					// browser confirm box). Cancel and Escape go back to Settings, where Add source was pressed.
					. 'var t=' . wp_json_encode($texts, JSON_HEX_TAG | JSON_HEX_AMP) . ';'
					. "var d=document.createElement('dialog');d.className='sbtt-connect-dialog';d.setAttribute('aria-labelledby','sbtt-connect-title');d.setAttribute('aria-describedby','sbtt-connect-text');"
					. "d.style.cssText='box-sizing:border-box;max-width:440px;width:calc(100% - 32px);padding:24px;border:0;border-radius:8px;box-shadow:0 12px 40px rgba(0,0,0,.25);font-size:14px;color:#141B38;';"
					. "var h=document.createElement('h2');h.id='sbtt-connect-title';h.textContent=t.title;h.style.cssText='margin:0 0 8px;font-size:18px;';"
					. "var m=document.createElement('p');m.id='sbtt-connect-text';m.textContent=t.text;m.style.cssText='margin:0 0 20px;color:#434960;';"
					. "var r=document.createElement('div');r.style.cssText='display:flex;justify-content:flex-end;gap:8px;';"
					. "function btn(l,primary){var b=document.createElement('button');b.type='button';b.textContent=l;b.className='button'+(primary?' button-primary':'');return b;}"
					. "var no=btn(t.cancel,false),go=btn(t.go,true);r.appendChild(no);r.appendChild(go);"
					. "d.appendChild(h);d.appendChild(m);d.appendChild(r);document.body.appendChild(d);"
					. "function back(){window.location.href=t.back;}"
					. "no.addEventListener('click',back);d.addEventListener('cancel',function(e){e.preventDefault();back();});"
					. "go.addEventListener('click',function(){go.disabled=true;no.disabled=true;f.submit();});"
					. "d.showModal();go.focus();})();";
				// wp_print_inline_script_tag() needs WP 5.7, plugin supports 5.2.
				echo '<script>' . $script . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}, 20);
		}

		return $builder_data;
	}

	/**
	 * Get Feed Info by ID
	 * This populates the feed builder with the feed info
	 */
	public function customizerFeedData()
	{
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if (! isset($_GET['feed_id'])) {
			return array();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$feed_id = absint($_GET['feed_id']);

		$feed_data = new FeedSettings($feed_id);
		$feed_settings = $feed_data->get_feed_settings();

		if (empty($feed_settings)) {
			return array();
		}

		$feed_info = $feed_data->get_feed_info();
		$sources = $feed_data->get_connected_feed_sources();

		$feed = new Feed($feed_settings, $feed_id, new FeedCache($feed_id, 12 * HOUR_IN_SECONDS));
		$feed->init();
		$feed->get_set_cache();
		$posts  = $feed->get_post_set_page();
		$errors = $feed->get_errors();

		if (isset($feed_settings['sortRandomEnabled']) && $feed_settings['sortRandomEnabled'] === true) {
			shuffle($posts);
		}

		return [
			'feed_info'   => $feed_info,
			'settings'    => $feed_settings,
			'posts'       => ! empty($posts) ? $posts : [],
			'errors'      => ! empty($errors) ? $errors : [],
			'sourcesList' => $sources,
		];
	}

	/**
	 * Get Templates
	 *
	 * @return array
	 *
	 * @since 1.0
	 */
	public function getTemplatesList()
	{
		return [
			[
				'type'  => 'default',
				'title' => __('Default', 'feeds-for-tiktok'),
			],
			[
				'type'  => 'cards',
				'title' => __('Cards', 'feeds-for-tiktok'),
				'upsellModal' => 'basicTemplateModal',
			],
			[
				'type'  => 'list',
				'title' => __('List', 'feeds-for-tiktok'),
				'upsellModal' => 'basicTemplateModal',
			],
			[
				'type' => 'latest_video',
				'title' => __('Latest Video', 'feeds-for-tiktok'),
				'upsellModal' => 'basicTemplateModal',
			],
			[
				'type'  => 'carousel',
				'title' => __('Carousel', 'feeds-for-tiktok'),
				'upsellModal' => 'plusTemplateModal',
			],
			[
				'type' => 'showcase_carousel',
				'title' => __('Showcase Carousel', 'feeds-for-tiktok'),
				'upsellModal' => 'plusTemplateModal',
			],
			[
				'type' => 'gallery',
				'title' => __('Gallery', 'feeds-for-tiktok'),
				'upsellModal' => 'plusTemplateModal',
			],
			[
				'type' => 'widget',
				'title' => __('Widget', 'feeds-for-tiktok'),
				'upsellModal' => 'plusTemplateModal',
			]
		];
	}

	/**
	 * Get Feed Types
	 *
	 * @return array
	 *
	 * @since 1.0
	 */
	public function getFeedtypesList()
	{
		return [
			[
				'type'  => 'own_timeline',
				'title' => __('My Timeline', 'feeds-for-tiktok'),
				'info'  => __('Create a feed from your own TikTok posts', 'feeds-for-tiktok'),
			],
		];
	}
}
