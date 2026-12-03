<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Admin Skin: a token-driven skin over the real wp-admin.
 *
 * Nothing here replaces a screen. The extension enqueues three CSS layers
 * (tokens resolved from the active skin.json, the structure layer for the
 * sidebar / top bar / canvas, the primitives layer for tables, boxes, forms
 * and notices) plus one small vanilla script that regroups the menu, builds
 * the top bar, collects notices and persists the viewer's mode and accent.
 * Because the markup underneath is still core's, every screen — core,
 * UnysonPlus, WooCommerce, any plugin — keeps working and is restyled at once.
 */
class FW_Extension_Admin_Skin extends FW_Extension {

	/** User-meta key for per-user preferences (mode, accent, off). */
	const USER_META = 'fw_admin_skin_prefs';

	/** How many muted-notice keys one user may accumulate. */
	const MUTED_MAX = 200;

	/** Colour-scheme id registered with wp_admin_css_color(). */
	const COLOR_SCHEME = 'unysonplus';

	/** @var FW_Admin_Skin_Registry */
	private $registry;

	/** @var bool|null memoised "does the skin apply to this request". */
	private $enabled = null;

	/** @var FW_Admin_Skin_Menu_Layout */
	public $menu_layout;

	/** @var FW_Admin_Skin_Settings_Page */
	public $settings_page;

	/**
	 * @internal
	 */
	public function _init() {
		require_once $this->get_declared_path( '/includes/class-fw-admin-skin-registry.php' );
		require_once $this->get_declared_path( '/includes/menu-groups.php' );
		require_once $this->get_declared_path( '/includes/class-fw-admin-skin-menu-layout.php' );
		require_once $this->get_declared_path( '/includes/class-fw-admin-skin-settings-page.php' );

		$this->registry = new FW_Admin_Skin_Registry( $this );
		$this->menu_layout = new FW_Admin_Skin_Menu_Layout( $this );
		$this->settings_page = new FW_Admin_Skin_Settings_Page( $this );

		// wp-login.php is NOT is_admin(), so these are registered before the
		// guard below. The screen also runs through its own gate rather than
		// is_enabled(), which requires a logged-in user -- and the whole point
		// of this one is that nobody is logged in yet.
		add_action( 'login_enqueue_scripts', [ $this, '_action_enqueue_login' ] );
		add_action( 'login_head', [ $this, '_action_login_mode_script' ], 0 );
		add_filter( 'login_body_class', [ $this, '_filter_login_body_class' ] );
		add_filter( 'login_headerurl', [ $this, '_filter_login_headerurl' ] );
		add_filter( 'login_headertext', [ $this, '_filter_login_headertext' ] );

		if ( ! is_admin() ) {
			return;
		}

		add_action( 'admin_init', [ $this, '_action_register_color_scheme' ] );
		add_filter( 'get_user_option_admin_color', [ $this, '_filter_admin_color' ], 20 );
		add_action( 'admin_enqueue_scripts', [ $this, '_action_enqueue' ], 5 );
		add_action( 'admin_enqueue_scripts', [ $this, '_action_enqueue_instant_nav' ], 20 );
		add_action( 'admin_head', [ $this, '_action_head_mode_script' ], 0 );

		// The Customizer is skinned through its OWN path, not is_enabled().
		// It gets the tokens plus one scoped stylesheet and never the structure
		// layer: there is no #adminmenu or #wpadminbar in there to restyle, and
		// the preview iframe beside the controls is front-end output, so it is
		// left exactly as the visitor will see it.
		add_action( 'customize_controls_enqueue_scripts', [ $this, '_action_enqueue_customizer' ] );
		add_action( 'customize_controls_print_scripts', [ $this, '_action_customizer_mode_script' ], 0 );
		add_filter( 'admin_body_class', [ $this, '_filter_body_class' ] );
		add_action( 'wp_ajax_fw_admin_skin_prefs', [ $this, '_ajax_save_prefs' ] );

		// Core screens that do not apply to the active theme.
		add_action( 'admin_menu', [ $this, '_action_hide_menu_items' ], 999 );
		add_action( 'admin_init', [ $this, '_action_guard_hidden_screens' ] );
		add_action( 'admin_notices', [ $this, '_action_hidden_screen_notice' ] );
		add_action( 'admin_notices', [ $this, '_action_intro_notice' ] );
		add_action( 'wp_ajax_fw_admin_skin_dismiss_intro', [ $this, '_ajax_dismiss_intro' ] );
		add_filter( 'tiny_mce_before_init', [ $this, '_filter_tinymce_dark_canvas' ] );

		// The way back for a user who switched to the classic admin.
		add_action( 'personal_options', [ $this, '_action_profile_field' ] );
		add_action( 'personal_options_update', [ $this, '_action_profile_save' ] );
		add_action( 'admin_bar_menu', [ $this, '_action_admin_bar_restore' ], 90 );
	}

	/**
	 * Should a screen that only serves block themes be hidden?
	 *
	 * 'auto' (the default) hides it only while a CLASSIC theme is active, so
	 * it comes back by itself the moment the site switches to a block theme.
	 *
	 * @param string $which 'design' (Site Editor) or 'fonts' (Font Library)
	 */
	public function hides_screen( $which ) {
		$settings = $this->get_settings();
		$mode     = isset( $settings[ 'hide_' . $which ] ) ? $settings[ 'hide_' . $which ] : 'auto';

		if ( 'no' === $mode ) {
			$hide = false;
		} elseif ( 'yes' === $mode ) {
			$hide = true;
		} else {
			$hide = function_exists( 'wp_is_block_theme' ) ? ! wp_is_block_theme() : true;
		}

		/**
		 * Filters whether the admin skin hides a block-theme-only screen
		 * ('design' = the Site Editor, 'fonts' = the Font Library).
		 */
		return (bool) apply_filters( 'fw_ext_admin_skin_hide_screen', $hide, $which, $mode );
	}

	/**
	 * Remove the menu items for screens that do not apply to this theme.
	 */
	public function _action_hide_menu_items() {
		if ( $this->hides_screen( 'design' ) ) {
			remove_submenu_page( 'themes.php', 'site-editor.php' );
		}
		if ( $this->hides_screen( 'fonts' ) ) {
			remove_submenu_page( 'themes.php', 'font-library.php' );
		}
	}

	/**
	 * Hiding the menu item leaves the URL live, and a plugin may deep-link to
	 * it, so send those requests somewhere useful instead of a dead end.
	 */
	public function _action_guard_hidden_screens() {
		global $pagenow;

		if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		$map = [
			'site-editor.php'  => 'design',
			'font-library.php' => 'fonts',
		];

		if ( ! isset( $map[ $pagenow ] ) || ! $this->hides_screen( $map[ $pagenow ] ) ) {
			return;
		}

		$to = admin_url( 'themes.php?page=fw-settings' );

		/** Filters where a hidden block-theme-only screen redirects to. */
		$to = apply_filters( 'fw_ext_admin_skin_hidden_screen_redirect', $to, $map[ $pagenow ] );

		wp_safe_redirect( add_query_arg( 'fw-admin-skin-hidden', $map[ $pagenow ], $to ) );
		exit;
	}

	/**
	 * Opt-in: tint the classic editor's writing area in dark mode.
	 *
	 * That area is an IFRAME rendering the theme's editor styles, i.e. a
	 * preview of the published page, which is why this is off by default.
	 * The style goes in through TinyMCE's own content_style so it lands
	 * inside the iframe and nowhere else — Gutenberg and the front end are
	 * untouched. The viewer's mode is read server-side: "system" cannot be
	 * resolved in PHP, so it also gets the media query.
	 */
	public function _filter_tinymce_dark_canvas( $init ) {
		$settings = $this->get_settings();

		if ( empty( $settings['dark_canvas'] ) || ! $this->is_enabled() ) {
			return $init;
		}

		$mode = $this->get_mode();

		if ( 'light' === $mode ) {
			return $init;
		}

		$skin = $this->registry->resolve( $settings['skin'] );
		$dark = isset( $skin['tokens']['dark'] ) ? $skin['tokens']['dark'] : [];
		$bg   = isset( $dark['panel'] ) ? $dark['panel'] : '#161619';
		$fg   = isset( $dark['text'] ) ? $dark['text'] : '#ececee';
		$link = isset( $dark['accent2'] ) ? $dark['accent2'] : '#928afa';

		$css = sprintf(
			'html,body.mce-content-body{background:%1$s !important;color:%2$s !important;}'
			. 'body.mce-content-body a{color:%3$s;}'
			. 'body.mce-content-body h1,body.mce-content-body h2,body.mce-content-body h3,'
			. 'body.mce-content-body h4,body.mce-content-body h5,body.mce-content-body h6,'
			. 'body.mce-content-body strong,body.mce-content-body th{color:%2$s;}'
			. 'body.mce-content-body blockquote{color:%2$s;border-left-color:%3$s;}'
			. 'body.mce-content-body hr{border-color:rgba(255,255,255,.18);}'
			. 'body.mce-content-body code,body.mce-content-body pre{background:rgba(255,255,255,.07);color:%2$s;}',
			$bg,
			$fg,
			$link
		);

		if ( 'system' === $mode ) {
			$css = '@media (prefers-color-scheme: dark){' . $css . '}';
		}

		$init['content_style'] = ( isset( $init['content_style'] ) ? $init['content_style'] . ' ' : '' ) . $css;

		return $init;
	}

	/**
	 * Say why, once, after a redirect from a hidden screen.
	 */
	public function _action_hidden_screen_notice() {
		if ( empty( $_GET['fw-admin-skin-hidden'] ) ) {
			return;
		}

		$which = sanitize_key( wp_unslash( $_GET['fw-admin-skin-hidden'] ) );
		$label = 'fonts' === $which ? __( 'Fonts', 'fw' ) : __( 'Design', 'fw' );

		printf(
			'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
			esc_html( sprintf(
				/* translators: %s: the hidden screen's name, e.g. "Design". */
				__( 'Appearance → %s only applies to block themes, so it is hidden while a classic theme is active. Styling for this theme lives here, in Theme Settings. You can change this in Unyson+ → Extensions → Admin Skin.', 'fw' ),
				$label
			) )
		);
	}

	/**
	 * Profile → Personal Options: a checkbox that mirrors the per-user "off".
	 */
	public function _action_profile_field( $user ) {
		if ( ! $this->get_settings()['allow_user_prefs'] || (int) $user->ID !== get_current_user_id() ) {
			return;
		}
		$prefs = $this->get_user_prefs( $user->ID );
		?>
		<tr class="fw-admin-skin-profile">
			<th scope="row"><?php esc_html_e( 'Admin skin', 'fw' ); ?></th>
			<td>
				<label for="fw_admin_skin_on">
					<input type="checkbox" name="fw_admin_skin_on" id="fw_admin_skin_on" value="1" <?php checked( empty( $prefs['off'] ) ); ?> />
					<?php esc_html_e( 'Use the UnysonPlus admin skin (untick for the classic WordPress admin)', 'fw' ); ?>
				</label>
			</td>
		</tr>
		<?php
	}

	public function _action_profile_save( $user_id ) {
		if ( (int) $user_id !== get_current_user_id() || ! isset( $_POST['_wpnonce'] ) ) {
			return;
		}
		if ( ! $this->get_settings()['allow_user_prefs'] ) {
			return;
		}
		$prefs = $this->get_user_prefs( $user_id );
		if ( empty( $_POST['fw_admin_skin_on'] ) ) {
			$prefs['off'] = 1;
		} else {
			unset( $prefs['off'] );
		}
		update_user_meta( $user_id, self::USER_META, $prefs );
	}

	/**
	 * When the viewer has opted out, keep a one-click way back in the bar.
	 */
	public function _action_admin_bar_restore( $wp_admin_bar ) {
		if ( ! is_admin() || $this->is_enabled() ) {
			return;
		}
		$prefs = $this->get_user_prefs();
		if ( empty( $prefs['off'] ) ) {
			return;
		}
		$wp_admin_bar->add_node( [
			'id'     => 'fw-admin-skin-restore',
			'parent' => 'top-secondary',
			'title'  => __( 'Turn on admin skin', 'fw' ),
			'href'   => wp_nonce_url( admin_url( 'admin-ajax.php?action=fw_admin_skin_prefs&off=0&redirect=1' ), 'fw_admin_skin_prefs', 'nonce' ),
		] );
	}

	/** @return FW_Admin_Skin_Registry */
	public function registry() {
		return $this->registry;
	}

	/**
	 * Extension settings with defaults applied.
	 */
	public function get_settings() {
		$values = (array) fw_get_db_ext_settings_option( $this->get_name() );

		$defaults = [
			'skin'             => 'default',
			'default_mode'     => 'light',
			'density'          => 'comfortable',
			'accent'           => '',
			'allow_user_prefs' => true,
			'group_menu'       => true,
			'notice_tray'      => true,
			'sidebar_search'   => true,
			'show_wp_logo'     => true,
			'apply_to_editor'  => true,
			'skin_customizer'  => true,
			'skin_login'       => true,
			'account_placement' => 'sidebar',
			'dark_canvas'      => false,
			'hide_design'      => 'auto',
			'hide_fonts'       => 'auto',
			'bg'               => [ 'type' => 'none' ],
			'bg_scrim'         => '34',
			'bg_blur'          => '18',
			'allow_user_bg'    => true,
			'instant_nav'      => false,
			'instant_nav_top'  => '3',
			'instant_nav_fade' => true,
		];

		$out = [];
		foreach ( $defaults as $k => $d ) {
			$v = isset( $values[ $k ] ) ? $values[ $k ] : $d;
			$out[ $k ] = is_bool( $d ) ? (bool) $v : $v;
		}

		if ( 'default' !== $out['skin'] && null === $this->registry->resolve( $out['skin'] ) ) {
			$out['skin'] = 'default';
		}

		return $out;
	}

	/**
	 * The viewer's own preferences (mode / accent / off), all optional.
	 */
	public function get_user_prefs( $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		$prefs   = $user_id ? get_user_meta( $user_id, self::USER_META, true ) : [];
		return is_array( $prefs ) ? $prefs : [];
	}

	/**
	 * Does the skin apply to the current admin request? The Customizer and
	 * the Site Editor draw their own chrome; builder canvases are full-screen
	 * apps; a user may have switched the skin off for themselves.
	 */
	public function is_enabled() {
		if ( null !== $this->enabled ) {
			return $this->enabled;
		}

		global $pagenow;

		$enabled = is_admin() && is_user_logged_in();

		if ( $enabled && in_array( $pagenow, [ 'customize.php', 'site-editor.php' ], true ) ) {
			$enabled = false;
		}

		if ( $enabled && ( isset( $_GET['fw-live-editor'] ) || isset( $_GET['elementor-preview'] ) || isset( $_GET['bricks'] ) ) ) {
			$enabled = false;
		}

		if ( $enabled ) {
			$settings = $this->get_settings();
			if ( ! $settings['apply_to_editor'] && in_array( $pagenow, [ 'post.php', 'post-new.php' ], true ) ) {
				$enabled = false;
			}
			if ( $settings['allow_user_prefs'] ) {
				$prefs = $this->get_user_prefs();
				if ( ! empty( $prefs['off'] ) ) {
					$enabled = false;
				}
			}
		}

		/** Filters whether the admin skin applies to the current request. */
		$this->enabled = (bool) apply_filters( 'fw_ext_admin_skin_enabled', $enabled );

		return $this->enabled;
	}

	/**
	 * The mode the viewer sees: light | dark | system.
	 */
	public function get_mode() {
		$settings = $this->get_settings();
		$mode     = $settings['default_mode'];

		if ( $settings['allow_user_prefs'] ) {
			$prefs = $this->get_user_prefs();
			if ( ! empty( $prefs['mode'] ) ) {
				$mode = $prefs['mode'];
			}
		}

		return in_array( $mode, [ 'light', 'dark', 'system' ], true ) ? $mode : 'light';
	}

	/**
	 * The accent hex that overrides the skin's, or '' for the skin default.
	 */
	public function get_accent() {
		$settings = $this->get_settings();
		$accent   = $settings['accent'];

		if ( $settings['allow_user_prefs'] ) {
			$prefs = $this->get_user_prefs();
			if ( ! empty( $prefs['accent'] ) ) {
				$accent = $prefs['accent'];
			}
		}

		return preg_match( '/^#[0-9a-f]{6}$/i', (string) $accent ) ? strtolower( $accent ) : '';
	}

	/**
	 * The notice keys this viewer has muted.
	 *
	 * Per user, never site-wide: one person deciding they never want to see a
	 * particular nag again is not a decision to make on everyone's behalf.
	 */
	public function get_muted_notices() {
		$prefs = $this->get_user_prefs();
		$list  = isset( $prefs['muted'] ) && is_array( $prefs['muted'] ) ? $prefs['muted'] : [];
		return array_values( array_filter( $list, function ( $k ) {
			return is_string( $k ) && preg_match( '/^n[a-z0-9]{1,12}$/', $k );
		} ) );
	}

	/**
	 * Comfortable or compact.
	 *
	 * Same shape as get_mode() / get_accent(): the site setting, overridden by
	 * the viewer's own when per-user preferences are on. What "compact" means
	 * in pixels is the skin's business, not this method's -- the registry
	 * derives it from whatever density the skin declares.
	 */
	public function get_density() {
		$settings = $this->get_settings();
		$density  = $settings['density'];

		if ( $settings['allow_user_prefs'] ) {
			$prefs = $this->get_user_prefs();
			if ( ! empty( $prefs['density'] ) ) {
				$density = $prefs['density'];
			}
		}

		return in_array( $density, [ 'comfortable', 'compact' ], true ) ? $density : 'comfortable';
	}

	/**
	 * The bundled gradient presets.
	 *
	 * These exist so the common case needs no upload at all. A gradient is
	 * also the safest default: it has no detail to compete with text, it
	 * weighs nothing, and it scales to any screen without going soft -- which
	 * is most of what goes wrong when someone points a background at a
	 * photograph.
	 *
	 * `solid` is the flat colour a preset collapses to when the image cannot
	 * be drawn (printing, a skin that declines the canvas).
	 *
	 * @return array slug => [ label, image, solid ]
	 */
	public static function bg_presets() {
		$presets = [
			'mesh'   => [
				'label' => __( 'Mesh', 'fw' ),
				'solid' => '#0a1030',
				'image' => 'radial-gradient(900px 600px at 12% 8%, #6d5cf6 0%, transparent 60%),'
					. 'radial-gradient(800px 700px at 88% 22%, #11b5c9 0%, transparent 55%),'
					. 'radial-gradient(900px 800px at 55% 95%, #f0538f 0%, transparent 55%),'
					. 'linear-gradient(140deg, #1b1340, #0a1030 60%, #06131f)',
			],
			'dusk'   => [
				'label' => __( 'Dusk', 'fw' ),
				'solid' => '#121a38',
				'image' => 'radial-gradient(700px 500px at 80% 10%, #ff9a5a 0%, transparent 60%),'
					. 'radial-gradient(900px 700px at 10% 80%, #3b2a7a 0%, transparent 60%),'
					. 'linear-gradient(160deg, #241a4d, #121a38 55%, #0b1224)',
			],
			'forest' => [
				'label' => __( 'Forest', 'fw' ),
				'solid' => '#061a28',
				'image' => 'radial-gradient(800px 600px at 20% 15%, #0f8a6a 0%, transparent 58%),'
					. 'radial-gradient(700px 600px at 85% 75%, #124b7a 0%, transparent 58%),'
					. 'linear-gradient(150deg, #06241f, #061a28 60%, #04121c)',
			],
			'slate'  => [
				'label' => __( 'Slate', 'fw' ),
				'solid' => '#171c28',
				'image' => 'linear-gradient(160deg, #2b3242, #171c28 70%)',
			],
			'sand'   => [
				'label' => __( 'Sand', 'fw' ),
				'solid' => '#e8ddcc',
				'image' => 'linear-gradient(160deg, #efe6d8, #e2d7c4 70%)',
			],
			'linen'  => [
				'label' => __( 'Linen', 'fw' ),
				'solid' => '#eef0f4',
				'image' => 'radial-gradient(700px 500px at 15% 10%, #ffffff 0%, transparent 60%),'
					. 'linear-gradient(155deg, #f4f6fa, #e4e8f0 75%)',
			],
		];

		/** Filters the bundled background gradient presets. */
		return apply_filters( 'fw_ext_admin_skin_bg_presets', $presets );
	}

	/**
	 * The background the viewer actually gets, with every reason it might not
	 * apply already resolved.
	 *
	 * A background is deliberately NOT part of the skin: it is the surface a
	 * skin sits on. Keeping the two apart means one skin can look like several
	 * things, every skin can use the feature, and a skin package stays a
	 * design system rather than a wallpaper.
	 *
	 * Four things can switch it off, in this order:
	 *   1. the site setting says none;
	 *   2. the active skin declares `"canvas": false` (Console and Classic do
	 *      -- they are opaque by design, and a photograph behind them only
	 *      makes them worse);
	 *   3. the viewer turned it off for themselves, which is the escape hatch
	 *      for anyone who finds it distracting;
	 *   4. the chosen type has nothing to show (an image type with no image).
	 *
	 * @return array {
	 *     @type bool   $active whether a canvas should be painted at all
	 *     @type string $image  a CSS <image> (gradient list or url()), or ''
	 *     @type string $solid  the flat colour behind it
	 *     @type float  $scrim  0..0.8
	 *     @type int    $blur   px
	 * }
	 */
	/**
	 * The background choice, flattened out of whichever shape it was saved in.
	 *
	 * Since 1.1.67 the four separate rows are one `bg` multi-picker, which
	 * nests: { type: 'image', image: { image: <upload>, behind: <colour> } },
	 * and stores ONLY the selected branch. Settings written before that are
	 * still flat -- bg_type / bg_preset / bg_color / bg_image -- so both are
	 * read here and the rest of the class never has to know which it got.
	 *
	 * @return array { type, preset, color, image }
	 */
	private function bg_choice() {
		$none = [ 'type' => 'none', 'preset' => 'mesh', 'color' => '', 'image' => '' ];
		$raw  = (array) fw_get_db_ext_settings_option( $this->get_name() );

		// Which shape is on disk cannot be decided by asking whether `bg` is
		// SET: fw_get_db_ext_settings_option() merges the option definitions'
		// defaults into what it returns, so `bg` is always there, reading
		// { type: 'none' } even on a site whose background was saved in the old
		// flat keys. Decide by MEANING instead -- the new shape wins whenever it
		// actually names a background, and only a silent one defers to the
		// legacy keys. After the settings screen is saved once the legacy keys
		// are gone (the form submits only the options it defines), so this
		// fallback is self-retiring.
		$new = $this->bg_read_nested( isset( $raw['bg'] ) ? $raw['bg'] : null, $none );
		if ( 'none' !== $new['type'] ) {
			return $new;
		}

		$old = $this->bg_read_flat( $raw, $none );
		return 'none' !== $old['type'] ? $old : $none;
	}

	/** The `bg` multi-picker shape: { type, <type>: { ...revealed... } }. */
	private function bg_read_nested( $bg, $out ) {
		if ( ! is_array( $bg ) ) {
			return $out;
		}

		$type = isset( $bg['type'] ) && is_string( $bg['type'] ) ? $bg['type'] : 'none';
		if ( ! in_array( $type, [ 'preset', 'color', 'image' ], true ) ) {
			return $out;
		}

		$group       = ( isset( $bg[ $type ] ) && is_array( $bg[ $type ] ) ) ? $bg[ $type ] : [];
		$out['type'] = $type;

		if ( isset( $group['preset'] ) && is_string( $group['preset'] ) && '' !== $group['preset'] ) {
			$out['preset'] = $group['preset'];
		}
		if ( isset( $group['image'] ) ) {
			$out['image'] = $group['image'];
		}
		// The colour is `color` under its own choice, and `behind` when it is
		// merely the backing an image loads over.
		foreach ( [ 'color', 'behind' ] as $k ) {
			if ( isset( $group[ $k ] ) && is_string( $group[ $k ] ) && '' !== $group[ $k ] ) {
				$out['color'] = $group[ $k ];
				break;
			}
		}

		return $out;
	}

	/** The flat bg_type / bg_preset / bg_color / bg_image shape (pre-1.1.67). */
	private function bg_read_flat( $raw, $out ) {
		if ( ! isset( $raw['bg_type'] ) || ! in_array( $raw['bg_type'], [ 'preset', 'color', 'image' ], true ) ) {
			return $out;
		}

		$out['type'] = $raw['bg_type'];
		foreach ( [ 'preset', 'color', 'image' ] as $k ) {
			if ( isset( $raw[ 'bg_' . $k ] ) && '' !== $raw[ 'bg_' . $k ] ) {
				$out[ $k ] = $raw[ 'bg_' . $k ];
			}
		}

		return $out;
	}

	public function get_background() {
		$settings = $this->get_settings();
		$skin     = $this->registry->resolve( $settings['skin'] );

		$off = [ 'active' => false, 'image' => '', 'solid' => '', 'scrim' => 0, 'blur' => 0 ];

		// The skin has the last word: one that declares canvas:false is opaque
		// by design and never shows a canvas.
		if ( isset( $skin['canvas'] ) && false === $skin['canvas'] ) {
			return $off;
		}

		if ( $settings['allow_user_bg'] ) {
			$prefs = $this->get_user_prefs();
			if ( ! empty( $prefs['plainbg'] ) ) {
				return $off;
			}
		}

		$bg   = $this->bg_choice();
		$type = $bg['type'];

		if ( 'none' === $type ) {
			return $off;
		}

		$presets = self::bg_presets();
		$image   = '';
		$solid   = '';

		if ( 'preset' === $type ) {
			$slug  = isset( $presets[ $bg['preset'] ] ) ? $bg['preset'] : key( $presets );
			$image = $presets[ $slug ]['image'];
			$solid = $presets[ $slug ]['solid'];
		} elseif ( 'color' === $type ) {
			$solid = $this->hex( $bg['color'] );
			if ( ! $solid ) {
				return $off;
			}
		} else {
			$url = $this->bg_image_url( $bg['image'] );
			if ( ! $url ) {
				return $off; // An image background with no image is no background.
			}
			$image = 'url("' . $url . '")';
			$solid = $this->hex( $bg['color'] ) ?: '#101420';
		}

		$scrim = max( 0, min( 80, (int) $settings['bg_scrim'] ) ) / 100;
		$blur  = max( 0, min( 40, (int) $settings['bg_blur'] ) );

		return [
			'active' => true,
			'image'  => $image,
			'solid'  => $solid,
			'scrim'  => $scrim,
			'blur'   => $blur,
		];
	}

	/** A six-digit hex, lowercased, or '' when the value is not one. */
	private function hex( $value ) {
		if ( is_array( $value ) ) {
			$value = isset( $value['hex'] ) ? $value['hex'] : '';
		}
		$value = trim( (string) $value );
		return preg_match( '/^#[0-9a-f]{6}$/i', $value ) ? strtolower( $value ) : '';
	}

	/**
	 * Resolve a stored background image value to a URL.
	 *
	 * The upload option type stores an array carrying an attachment id; older
	 * or hand-edited values may be a bare URL. Both are accepted, and the id
	 * is preferred because it survives a site move that a hardcoded URL does
	 * not.
	 */
	private function bg_image_url( $value ) {
		if ( is_array( $value ) ) {
			if ( ! empty( $value['attachment_id'] ) ) {
				$src = wp_get_attachment_image_url( (int) $value['attachment_id'], 'full' );
				if ( $src ) {
					return $src;
				}
			}
			$value = isset( $value['url'] ) ? $value['url'] : '';
		}

		$value = esc_url_raw( (string) $value );

		return $value ? $value : '';
	}

	/**
	 * The canvas tokens, as an inline CSS block.
	 *
	 * The scrim is emitted as a finished rgba() per mode rather than as a bare
	 * number the stylesheet has to assemble: a light admin needs a light veil
	 * and a dark one a dark veil, and the alternative (one colour plus a
	 * calc() inside color-mix) is both harder to read and less portable.
	 *
	 * @return string
	 */
	public function canvas_css() {
		$bg = $this->get_background();

		if ( empty( $bg['active'] ) ) {
			return '';
		}

		$alpha = rtrim( rtrim( number_format( (float) $bg['scrim'], 2, '.', '' ), '0' ), '.' );
		if ( '' === $alpha ) {
			$alpha = '0';
		}

		$vars = sprintf(
			'--upa-canvas-image:%s;--upa-canvas-solid:%s;--upa-canvas-blur:%dpx;',
			$bg['image'] ? $bg['image'] : 'none',
			$bg['solid'] ? $bg['solid'] : 'var(--upa-bg)',
			$bg['blur']
		);

		$light = '--upa-canvas-ink:#ffffff;--upa-canvas-veil:rgba(255,255,255,' . $alpha . ');';
		$dark  = '--upa-canvas-ink:#05070f;--upa-canvas-veil:rgba(5,7,15,' . $alpha . ');';

		return ':root{' . $vars . "}\n"
			. ':root,html[data-upa-mode="light"]{' . $light . "}\n"
			. 'html[data-upa-mode="dark"]{' . $dark . "}\n"
			. '@media (prefers-color-scheme:dark){html[data-upa-mode="system"]{' . $dark . "}}\n";
	}

	/**
	 * Register one wp-admin colour scheme so core's scheme-aware chrome
	 * (admin bar, menu, Gutenberg's --wp-admin-theme-color) follows the skin.
	 * The scheme stylesheet is ours and reads the tokens, so it is tiny.
	 */
	public function _action_register_color_scheme() {
		$settings = $this->get_settings();
		$skin     = $this->registry->resolve( $settings['skin'] );
		$colors   = isset( $skin['wp_color_scheme']['light'] ) ? $skin['wp_color_scheme']['light'] : [ '#f5f5f7', '#ffffff', '#5b4fe6', '#7a70f2' ];

		wp_admin_css_color(
			self::COLOR_SCHEME,
			__( 'UnysonPlus Admin Skin', 'fw' ),
			fw_min_uri( $this->get_declared_URI( '/static/css/colors.css' ) ),
			$colors,
			[ 'base' => '#8d8d97', 'focus' => '#ffffff', 'current' => '#ffffff' ]
		);
	}

	/**
	 * While the skin applies, every user is on our scheme; their own choice
	 * is untouched in the database and returns the moment the skin is off.
	 */
	public function _filter_admin_color( $value ) {
		if ( $this->is_enabled() ) {
			return self::COLOR_SCHEME;
		}

		// The Customizer runs its own path, but core's chrome in there is
		// scheme-aware too, so without this its accent stays the stock blue
		// while everything around it is the skin's.
		if ( is_customize_preview() && $this->is_customizer_enabled() ) {
			return self::COLOR_SCHEME;
		}

		return $value;
	}

	public function _filter_body_class( $classes ) {
		if ( ! $this->is_enabled() ) {
			return $classes;
		}
		$settings = $this->get_settings();
		$classes .= ' upa upa-skin-' . sanitize_html_class( $settings['skin'] );
		if ( $settings['group_menu'] ) {
			$classes .= ' upa-grouped';
		}
		// A skin reads this to decide whether to go translucent: it says a
		// canvas is configured, not merely that one is allowed.
		$bg = $this->get_background();
		if ( ! empty( $bg['active'] ) ) {
			$classes .= ' upa-has-canvas';
		}
		return $classes;
	}

	/**
	 * Set html[data-upa-mode] before anything paints. Runs at admin_head 0 so
	 * it precedes every stylesheet's first paint; the CSS keys off the
	 * attribute, and "system" is a media query, so there is no flash.
	 */
	public function _action_head_mode_script() {
		if ( ! $this->is_enabled() ) {
			return;
		}
		$bg = $this->get_background();

		printf(
			'<script>var d=document.documentElement;d.setAttribute("data-upa-mode",%s);'
				. 'd.setAttribute("data-upa-density",%s);%s</script>' . "\n",
			wp_json_encode( $this->get_mode() ),
			wp_json_encode( $this->get_density() ),
			// The canvas paints on <html>, so the class has to be there before
			// the first paint too -- otherwise the admin flashes its flat
			// background and then repaints with the canvas.
			empty( $bg['active'] ) ? '' : 'd.classList.add("upa-canvas");'
		);
	}

	public function _action_enqueue( $hook ) {
		if ( ! $this->is_enabled() ) {
			return;
		}

		$settings = $this->get_settings();
		$skin     = $this->registry->resolve( $settings['skin'] );
		$version  = $this->manifest->get_version();

		if ( ! $skin ) {
			return;
		}

		// 1. Tokens: inline, resolved from the skin (and the viewer's accent).
		wp_register_style( 'fw-admin-skin-tokens', false, [], $version );
		wp_enqueue_style( 'fw-admin-skin-tokens' );
		wp_add_inline_style( 'fw-admin-skin-tokens', $this->registry->css( $skin, $this->get_accent() ) );

		// 1b. The background canvas, if one is configured. Its tokens ride on
		// the same inline handle so they cannot land before the skin's.
		$canvas = $this->canvas_css();
		if ( $canvas ) {
			wp_add_inline_style( 'fw-admin-skin-tokens', $canvas );
		}

		// 2. Structure + 3. primitives. Depend on the tokens so order is fixed,
		// and on 'colors' so they load after core's scheme sheet.
		wp_enqueue_style(
			'fw-admin-skin-structure',
			fw_min_uri( $this->get_declared_URI( '/static/css/structure.css' ) ),
			[ 'fw-admin-skin-tokens', 'colors' ],
			$version
		);
		wp_enqueue_style(
			'fw-admin-skin-primitives',
			fw_min_uri( $this->get_declared_URI( '/static/css/primitives.css' ) ),
			[ 'fw-admin-skin-structure' ],
			$version
		);

		// 3b. The canvas layer: stands the skin's full-height surfaces down so
		// the background on <html> shows through. Only loaded when there is one.
		if ( $canvas ) {
			wp_enqueue_style(
				'fw-admin-skin-canvas',
				fw_min_uri( $this->get_declared_URI( '/static/css/canvas.css' ) ),
				[ 'fw-admin-skin-primitives' ],
				$version
			);
		}

		// 4. UnysonPlus surfaces: remaps the framework's own --u-* admin tokens.
		wp_enqueue_style(
			'fw-admin-skin-surfaces',
			fw_min_uri( $this->get_declared_URI( '/static/css/surfaces.css' ) ),
			[ 'fw-admin-skin-primitives' ],
			$version
		);

		// 5. Per-plugin partials, only when that plugin is active.
		foreach ( $this->plugin_partials( $hook ) as $slug ) {
			wp_enqueue_style(
				'fw-admin-skin-plugin-' . $slug,
				fw_min_uri( $this->get_declared_URI( '/static/css/plugins/' . $slug . '.css' ) ),
				[ 'fw-admin-skin-surfaces' ],
				$version
			);
		}

		// 6. A skin's own extra CSS (structure changes), last.
		//
		// "Last" has to mean last: a skin that restructures the admin -- a
		// floating sidebar, an inset content canvas -- is overriding rules
		// that live in surfaces.css and the plugin partials, not only in
		// primitives.css. Depending on primitives alone let those later
		// sheets win and a structural skin silently half-applied.
		if ( file_exists( $skin['_dir'] . '/skin.css' ) ) {
			$after = [ 'fw-admin-skin-surfaces' ];
			foreach ( $this->plugin_partials( $hook ) as $slug ) {
				$after[] = 'fw-admin-skin-plugin-' . $slug;
			}
			if ( $canvas ) {
				$after[] = 'fw-admin-skin-canvas';
			}

			// Bundled skins are built, so they have a .min.css beside them;
			// one installed from the Library may not, so fall back by hand
			// rather than enqueuing a URL that 404s.
			$skin_css = file_exists( $skin['_dir'] . '/skin.min.css' )
				? '/skin.min.css'
				: '/skin.css';

			wp_enqueue_style(
				'fw-admin-skin-skin',
				$skin['_url'] . $skin_css,
				$after,
				isset( $skin['version'] ) ? $skin['version'] : $version
			);
		}

		// 7. Behaviour.
		wp_enqueue_script(
			'fw-admin-skin',
			fw_min_uri( $this->get_declared_URI( '/static/js/admin-skin.js' ) ),
			[],
			$version,
			true
		);

		$user = wp_get_current_user();

		wp_localize_script( 'fw-admin-skin', 'fwAdminSkin', [
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'fw_admin_skin_prefs' ),
			'mode'      => $this->get_mode(),
			'accent'    => $this->get_accent(),
			'density'   => $this->get_density(),
			'mutedNotices' => $this->get_muted_notices(),
			'skin'      => $settings['skin'],
			'skinTitle' => isset( $skin['title'] ) ? $skin['title'] : $settings['skin'],
			'userPrefs' => $settings['allow_user_prefs'],
			'groupMenu' => $settings['group_menu'],
			'noticeTray' => $settings['notice_tray'],
			'sidebarSearch' => $settings['sidebar_search'],
			'showWpLogo' => $settings['show_wp_logo'],
			'groups'    => fw_ext_admin_skin_menu_groups(),
			'siteName'  => get_bloginfo( 'name' ),
			'siteUrl'   => home_url( '/' ),
			'adminUrl'  => admin_url(),
			'logo'      => $this->site_logo_url(),
			'accountPlacement' => $settings['account_placement'],
			'canvas'    => ! empty( $this->get_background()['active'] ),
			'userBg'    => $settings['allow_user_bg'],
			'plainBg'   => ! empty( $this->get_user_prefs()['plainbg'] ),
			'user'      => [
				'name'   => $user->display_name,
				'role'   => $this->user_role_label( $user ),
				'avatar' => get_avatar_url( $user->ID, [ 'size' => 64 ] ),
				'profile' => get_edit_profile_url( $user->ID ),
				'logout' => wp_logout_url(),
			],
			'i18n'      => [
				'search'      => __( 'Search menu…', 'fw' ),
				'notices'     => __( 'notices', 'fw' ),
				'notice'      => __( 'notice', 'fw' ),
				'show'        => __( 'Show', 'fw' ),
				'hide'        => __( 'Hide', 'fw' ),
				'light'       => __( 'Light', 'fw' ),
				'dark'        => __( 'Dark', 'fw' ),
				'system'      => __( 'System', 'fw' ),
				'appearance'  => __( 'Appearance', 'fw' ),
				'accent'      => __( 'Accent', 'fw' ),
				'reset'       => __( 'Skin default', 'fw' ),
				'density'     => __( 'Density', 'fw' ),
				'mute'        => __( 'Mute this notice', 'fw' ),
				'unmute'      => __( 'Show this notice again', 'fw' ),
				/* translators: %d: number of muted notices. */
				'mutedCount'  => __( '%d muted', 'fw' ),
				'comfortable' => __( 'Comfortable', 'fw' ),
				'compact'     => __( 'Compact', 'fw' ),
				'classic'     => __( 'Use classic wp-admin', 'fw' ),
				'viewSite'    => __( 'Visit site', 'fw' ),
				'editProfile' => __( 'Edit Profile', 'fw' ),
				'logOut'      => __( 'Log Out', 'fw' ),
				'collapse'    => __( 'Collapse sidebar', 'fw' ),
				'background'  => __( 'Background', 'fw' ),
				'plainBg'     => __( 'Plain background', 'fw' ),
				'noMatch'     => __( 'No menu item matches', 'fw' ),
			],
		] );

		$this->enqueue_commands( $version );
	}

	/**
	 * Instant navigation: build the screens a person uses most BEFORE they
	 * click, so wp-admin stops paying a full page build per menu click.
	 *
	 * Independent of the skin itself (someone on classic wp-admin gains the
	 * same speed), so it is gated on its own switch, not on is_enabled().
	 * All the choosing happens in the browser - usage is learned per user in
	 * localStorage and nothing is written to the database. The server's only
	 * job is to say how many screens may be built ahead.
	 *
	 * @internal
	 */
	public function _action_enqueue_instant_nav() {
		if ( ! is_user_logged_in() ) {
			return;
		}
		$settings = $this->get_settings();
		if ( empty( $settings['instant_nav'] ) ) {
			return;
		}

		// Full-screen apps route themselves and are not menu-driven.
		global $pagenow;
		if ( in_array( $pagenow, [ 'customize.php', 'site-editor.php' ], true ) ) {
			return;
		}

		$version = $this->manifest->get_version();
		$top     = max( 0, min( 5, (int) $settings['instant_nav_top'] ) );

		wp_enqueue_script(
			'fw-admin-instant-nav',
			fw_min_uri( $this->get_declared_URI( '/static/js/instant-nav.js' ) ),
			[],
			$version,
			true
		);
		wp_localize_script( 'fw-admin-instant-nav', 'fwInstantNav', [
			'top'  => $top,
			'user' => get_current_user_id(),
			'site' => get_current_blog_id(),
		] );

		if ( ! empty( $settings['instant_nav_fade'] ) ) {
			// Cross-document view transition: the new screen fades in instead of
			// flashing white, and the sidebar is pinned so only the content moves.
			// Both pages must opt in, which every admin page does while this is on.
			// Skipped entirely for people who ask for reduced motion.
			wp_register_style( 'fw-admin-instant-nav', false, [], $version );
			wp_enqueue_style( 'fw-admin-instant-nav' );
			wp_add_inline_style(
				'fw-admin-instant-nav',
				'@media (prefers-reduced-motion: no-preference){'
				. '@view-transition{navigation:auto}'
				. '#adminmenuwrap{view-transition-name:fw-adminmenu}'
				. '::view-transition-old(root),::view-transition-new(root){animation-duration:.16s}'
				. '}'
			);
		}
	}

	/**
	 * UnysonPlus entries for WordPress's own Command Palette.
	 *
	 * Core ships the palette (6.3+) and the skin already styles it; what it
	 * cannot know is anything about this plugin, so the one shortcut that
	 * reaches every screen could not reach the ones UnysonPlus adds. The list
	 * is built HERE rather than in JS so the capability checks stay on the
	 * server: a screen the viewer cannot open is never sent, so it can never
	 * be offered and then refused.
	 */
	private function enqueue_commands( $version ) {
		if ( ! wp_script_is( 'wp-commands', 'registered' ) ) {
			return; // Pre-6.3: no palette to add to.
		}

		$commands = [];

		if ( current_user_can( 'edit_theme_options' ) ) {
			$slug = function_exists( 'fw' ) ? fw()->backend->_get_settings_page_slug() : 'fw-settings';
			$commands[] = [
				'name'  => 'unysonplus/theme-settings',
				'label' => __( 'Theme Settings', 'fw' ),
				'url'   => admin_url( 'themes.php?page=' . $slug ),
			];
		}

		if ( current_user_can( 'manage_options' ) ) {
			$commands[] = [
				'name'  => 'unysonplus/extensions',
				'label' => __( 'Unyson+ Extensions', 'fw' ),
				'url'   => admin_url( 'admin.php?page=fw-extensions' ),
			];
			$commands[] = [
				'name'  => 'unysonplus/admin-skin-settings',
				'label' => __( 'Admin Skin settings', 'fw' ),
				'url'   => FW_Admin_Skin_Settings_Page::url(),
			];
		}

		/**
		 * Filters the UnysonPlus commands added to the Command Palette.
		 *
		 * Each entry is [ 'name' => …, 'label' => …, 'url' => …, 'searchLabel' => … ].
		 * Anything added here is offered as-is, so check capabilities first.
		 */
		$commands = apply_filters( 'fw_ext_admin_skin_commands', $commands );

		wp_enqueue_script(
			'fw-admin-skin-commands',
			fw_min_uri( $this->get_declared_URI( '/static/js/commands.js' ) ),
			[ 'wp-commands', 'wp-data' ],
			$version,
			true
		);

		$settings = $this->get_settings();

		wp_localize_script( 'fw-admin-skin-commands', 'fwAdminSkinCommands', [
			'commands'  => array_values( (array) $commands ),
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'fw_admin_skin_prefs' ),
			'userPrefs' => (bool) $settings['allow_user_prefs'],
			'i18n'      => [
				'toggleMode'    => __( 'Toggle light / dark mode', 'fw' ),
				'toggleDensity' => __( 'Toggle comfortable / compact density', 'fw' ),
			],
		] );
	}

	/**
	 * Plugin partials to load for this screen, by active plugin + hook.
	 *
	 * @return string[] partial slugs (files in static/css/plugins/)
	 */
	private function plugin_partials( $hook ) {
		$partials = [];

		if ( class_exists( 'WooCommerce' ) ) {
			$partials[] = 'woocommerce';
		}
		if ( class_exists( 'ACF' ) ) {
			$partials[] = 'acf';
		}
		if ( defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) ) {
			$partials[] = 'seo';
		}

		$out = [];
		foreach ( array_unique( $partials ) as $slug ) {
			if ( file_exists( $this->get_declared_path( '/static/css/plugins/' . $slug . '.css' ) ) ) {
				$out[] = $slug;
			}
		}

		/** Filters the per-plugin CSS partial slugs loaded on the current admin screen. */
		return apply_filters( 'fw_ext_admin_skin_plugin_partials', $out, $hook );
	}

	/**
	 * The brand mark is 30px square, so only the (square) site icon fits;
	 * a custom logo is usually wide and unreadable at that size.
	 */
	private function site_logo_url() {
		$icon = get_site_icon_url( 128 );
		return $icon ? $icon : '';
	}

	private function user_role_label( $user ) {
		if ( is_multisite() && is_super_admin( $user->ID ) ) {
			return __( 'Super Admin', 'fw' );
		}
		$roles = (array) $user->roles;
		if ( ! $roles ) {
			return '';
		}
		$wp_roles = wp_roles();
		$role     = reset( $roles );
		return isset( $wp_roles->role_names[ $role ] ) ? translate_user_role( $wp_roles->role_names[ $role ] ) : $role;
	}

	/**
	 * Save the viewer's mode / accent / off preference from the top bar.
	 */
	public function _ajax_save_prefs() {
		check_ajax_referer( 'fw_admin_skin_prefs', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( [ 'message' => __( 'Not logged in.', 'fw' ) ], 403 );
		}

		$settings = $this->get_settings();
		if ( ! $settings['allow_user_prefs'] ) {
			wp_send_json_error( [ 'message' => __( 'Per-user preferences are disabled.', 'fw' ) ], 403 );
		}

		$prefs = $this->get_user_prefs();

		// The "Turn on admin skin" bar link: a GET that flips "off" and goes back.
		if ( isset( $_GET['redirect'] ) && isset( $_GET['off'] ) ) {
			unset( $prefs['off'] );
			update_user_meta( get_current_user_id(), self::USER_META, $prefs );
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
			exit;
		}

		if ( isset( $_POST['mode'] ) ) {
			$mode = sanitize_key( wp_unslash( $_POST['mode'] ) );
			if ( in_array( $mode, [ 'light', 'dark', 'system' ], true ) ) {
				$prefs['mode'] = $mode;
			}
		}

		if ( isset( $_POST['accent'] ) ) {
			$accent = strtolower( sanitize_text_field( wp_unslash( $_POST['accent'] ) ) );
			if ( preg_match( '/^#[0-9a-f]{6}$/', $accent ) ) {
				$prefs['accent'] = $accent;
			} else {
				unset( $prefs['accent'] );
			}
		}

		// Muted notices. Stored as opaque keys the browser computes from a
		// notice's own text -- the server never needs to know what they mean,
		// only that they are short and safe to store. The cap is what stops a
		// noisy install growing user meta without bound.
		foreach ( [ 'mute', 'unmute' ] as $action ) {
			if ( ! isset( $_POST[ $action ] ) ) {
				continue;
			}
			$key = sanitize_key( wp_unslash( $_POST[ $action ] ) );
			if ( ! preg_match( '/^n[a-z0-9]{1,12}$/', $key ) ) {
				continue;
			}
			$list = isset( $prefs['muted'] ) && is_array( $prefs['muted'] ) ? $prefs['muted'] : [];
			$list = array_values( array_diff( $list, [ $key ] ) );
			if ( 'mute' === $action ) {
				$list[] = $key;
				if ( count( $list ) > self::MUTED_MAX ) {
					$list = array_slice( $list, -self::MUTED_MAX );
				}
			}
			$prefs['muted'] = $list;
		}

		if ( isset( $_POST['density'] ) ) {
			$density = sanitize_key( wp_unslash( $_POST['density'] ) );
			if ( in_array( $density, [ 'comfortable', 'compact' ], true ) ) {
				$prefs['density'] = $density;
			}
		}

		if ( isset( $_POST['plainbg'] ) ) {
			if ( '1' === (string) $_POST['plainbg'] ) {
				$prefs['plainbg'] = 1;
			} else {
				unset( $prefs['plainbg'] );
			}
		}

		if ( isset( $_POST['off'] ) ) {
			if ( '1' === (string) $_POST['off'] ) {
				$prefs['off'] = 1;
			} else {
				unset( $prefs['off'] );
			}
		}

		update_user_meta( get_current_user_id(), self::USER_META, $prefs );

		wp_send_json_success( $prefs );
	}

	/**
	 * A one-time hello, shown after the extension is seeded active on a fresh
	 * install (see framework/includes/default-extensions.php).
	 *
	 * Restyling the whole admin without asking is a big visual change, so the
	 * notice exists to say what happened and — more importantly — to name the
	 * two ways back, before the user goes looking for a setting that is not
	 * where they would expect it. It is dismissed permanently, per user.
	 *
	 * @internal
	 */
	public function _action_intro_notice() {
		if ( ! get_option( 'unysonplus_admin_skin_intro_notice' ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( get_user_meta( get_current_user_id(), 'fw_admin_skin_intro_dismissed', true ) ) {
			return;
		}

		// Built through the manager rather than guessed: the Extensions page slug
		// differs on a network admin, and the per-extension screen is a sub-page
		// of it, not a menu page of its own.
		// Built through the manager rather than guessed: the per-extension screen
		// is a SUB-PAGE of the Extensions page, and both resolve differently in a
		// network admin. get_link() is private, so the list URL comes from the
		// page slug the manager exposes.
		$manager        = fw()->extensions->manager;
		$extensions_url = menu_page_url( $manager->get_page_slug(), false );
		$settings_url   = $manager->get_extension_link( 'admin-skin' ) . '&tab=settings';

		echo '<div class="notice notice-info is-dismissible" data-fw-admin-skin-intro="1"><p><strong>'
			. esc_html__( 'The UnysonPlus Admin Skin is on.', 'fw' ) . '</strong> '
			. esc_html__( 'Your WordPress admin has a refreshed look: a grouped sidebar, a slim top bar, and light / dark / system modes you can switch from the palette icon in the top bar.', 'fw' )
			. '</p><p>'
			. sprintf(
				/* translators: 1: link to the extension settings, 2: link to the Extensions manager */
				wp_kses(
					__( 'Prefer the original WordPress admin? Switch just yourself back from your <a href="%1$s">profile</a>, or turn it off for the whole site in <a href="%2$s">Unyson+ &rarr; Extensions</a>.', 'fw' ),
					array( 'a' => array( 'href' => array() ) )
				),
				esc_url( admin_url( 'profile.php' ) ),
				esc_url( $extensions_url )
			)
			. ' '
			. sprintf(
				/* translators: %s: link to the Admin Skin settings screen */
				wp_kses(
					__( 'Its own options live in <a href="%s">Admin Skin settings</a>.', 'fw' ),
					array( 'a' => array( 'href' => array() ) )
				),
				esc_url( $settings_url )
			)
			. '</p></div>';

		// Dismissing a core notice is a client-side affair, so the X has to tell
		// us about it or the notice returns on the next page load.
		$nonce = wp_create_nonce( 'fw_admin_skin_intro' );
		echo '<script>jQuery(function($){$(document).on("click","[data-fw-admin-skin-intro] .notice-dismiss",function(){'
			. '$.post(ajaxurl,{action:"fw_admin_skin_dismiss_intro",nonce:"' . esc_js( $nonce ) . '"});});});</script>';
	}

	/**
	 * @internal
	 */
	public function _ajax_dismiss_intro() {
		check_ajax_referer( 'fw_admin_skin_intro', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error();
		}

		update_user_meta( get_current_user_id(), 'fw_admin_skin_intro_dismissed', 1 );
		wp_send_json_success();
	}


	/**
	 * Does the skin apply to the Customizer's control pane?
	 *
	 * Deliberately separate from is_enabled(), which stays false on
	 * customize.php. The full skin cannot run there: its structure layer
	 * rebuilds #adminmenu and #wpadminbar into a sidebar and top bar, and the
	 * Customizer has neither, so loading it would restyle nothing and risk
	 * breaking the pane's fixed layout. This path loads the tokens plus one
	 * scoped stylesheet instead.
	 *
	 * The per-user "off" switch still wins, so a user on the classic admin
	 * gets the classic Customizer too.
	 */
	public function is_customizer_enabled() {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		$settings = $this->get_settings();

		if ( empty( $settings['skin_customizer'] ) ) {
			return false;
		}

		if ( $settings['allow_user_prefs'] ) {
			$prefs = $this->get_user_prefs();
			if ( ! empty( $prefs['off'] ) ) {
				return false;
			}
		}

		/** Filters whether the skin applies to the Customizer's control pane. */
		return (bool) apply_filters( 'fw_ext_admin_skin_customizer_enabled', true );
	}

	/**
	 * Tokens + the scoped Customizer stylesheet, on the CONTROLS frame only.
	 *
	 * `customize_controls_enqueue_scripts` fires for the controls document and
	 * not for the preview iframe, which is what keeps the front-end preview
	 * untouched. There is deliberately no `customize_preview_init` counterpart.
	 *
	 * @internal
	 */
	public function _action_enqueue_customizer() {
		if ( ! $this->is_customizer_enabled() ) {
			return;
		}

		$settings = $this->get_settings();
		$skin     = $this->registry->resolve( $settings['skin'] );
		$version  = $this->manifest->get_version();

		if ( ! $skin ) {
			return;
		}

		wp_register_style( 'fw-admin-skin-customizer-tokens', false, [], $version );
		wp_enqueue_style( 'fw-admin-skin-customizer-tokens' );
		wp_add_inline_style( 'fw-admin-skin-customizer-tokens', $this->registry->css( $skin, $this->get_accent() ) );

		wp_enqueue_style(
			'fw-admin-skin-customizer',
			fw_min_uri( $this->get_declared_URI( '/static/css/customizer.css' ) ),
			[ 'fw-admin-skin-customizer-tokens' ],
			$version
		);
	}

	/**
	 * Set html[data-upa-mode] and the body class on the controls frame before
	 * it paints. The body class is `upa-customizer`, NOT `upa`: every rule in
	 * structure.css / primitives.css is scoped to `body.upa`, so this keeps
	 * the admin layers from reaching a screen they were not written for.
	 *
	 * @internal
	 */
	public function _action_customizer_mode_script() {
		if ( ! $this->is_customizer_enabled() ) {
			return;
		}

		$settings = $this->get_settings();

		// This hook prints in <head>, where document.body does not exist yet, so
		// the class is deferred while the MODE attribute is set immediately —
		// the CSS keys off the attribute plus core's own body.wp-customizer, so
		// it is fully styled on first paint. The class is for extenders only.
		printf(
			'<script>(function(d){d.documentElement.setAttribute("data-upa-mode",%s);' .
			'd.documentElement.setAttribute("data-upa-density",' . wp_json_encode( $this->get_density() ) . ');' .
			'var f=function(){d.body.classList.add("upa-customizer","upa-skin-%s");};' .
			'if(d.body){f();}else{d.addEventListener("DOMContentLoaded",f);}})(document);</script>' . "
",
			wp_json_encode( $this->get_mode() ),
			esc_js( sanitize_html_class( $settings['skin'] ) )
		);
	}

	/**
	 * Does the skin apply to wp-login.php?
	 *
	 * Deliberately separate from is_enabled(), which requires a logged-in
	 * user. There is no viewer to have preferences here either, so the site's
	 * own default mode and accent are what the screen uses.
	 */
	public function is_login_enabled() {
		$settings = $this->get_settings();

		if ( empty( $settings['skin_login'] ) ) {
			return false;
		}

		/** Filters whether the skin applies to wp-login.php. */
		return (bool) apply_filters( 'fw_ext_admin_skin_login_enabled', true );
	}

	/**
	 * Tokens + the login stylesheet.
	 *
	 * Only those two layers: structure.css and primitives.css are written
	 * against #adminmenu / #wpadminbar / .postbox, none of which exist here,
	 * and loading them would restyle shared classes (.button, .notice) for a
	 * layout they were never measured against.
	 *
	 * @internal
	 */
	public function _action_enqueue_login() {
		if ( ! $this->is_login_enabled() ) {
			return;
		}

		$settings = $this->get_settings();
		$skin     = $this->registry->resolve( $settings['skin'] );
		$version  = $this->manifest->get_version();

		if ( ! $skin ) {
			return;
		}

		wp_register_style( 'fw-admin-skin-login-tokens', false, [], $version );
		wp_enqueue_style( 'fw-admin-skin-login-tokens' );

		$css = $this->registry->css( $skin, $this->get_accent() );

		// The site icon, when there is one, is passed as a token rather than a
		// second inline <style>: the stylesheet decides how to draw it, this
		// only says what it is.
		if ( has_site_icon() ) {
			$css .= sprintf(
				":root{--upa-login-icon:url('%s')}
",
				esc_url( get_site_icon_url( 128 ) )
			);
		}

		wp_add_inline_style( 'fw-admin-skin-login-tokens', $css );

		wp_enqueue_style(
			'fw-admin-skin-login',
			fw_min_uri( $this->get_declared_URI( '/static/css/login.css' ) ),
			[ 'fw-admin-skin-login-tokens', 'login' ],
			$version
		);
	}

	/**
	 * html[data-upa-mode] before first paint, as in the admin.
	 *
	 * @internal
	 */
	public function _action_login_mode_script() {
		if ( ! $this->is_login_enabled() ) {
			return;
		}
		printf(
			'<script>var d=document.documentElement;d.setAttribute("data-upa-mode",%s);'
				. 'd.setAttribute("data-upa-density",%s);</script>' . "\n",
			wp_json_encode( $this->get_mode() ),
			wp_json_encode( $this->get_density() )
		);
	}

	/**
	 * @internal
	 */
	public function _filter_login_body_class( $classes ) {
		if ( ! $this->is_login_enabled() ) {
			return $classes;
		}

		$settings  = $this->get_settings();
		$classes[] = 'upa';
		$classes[] = 'upa-skin-' . sanitize_html_class( $settings['skin'] );

		if ( has_site_icon() ) {
			$classes[] = 'upa-login-icon';
		}

		return $classes;
	}

	/**
	 * The mark above the form links to wordpress.org by default, and reads
	 * "Powered by WordPress". On a skinned login that is the one element
	 * belonging to somebody else's brand, and the one link a visitor is most
	 * likely to click by mistake -- it leaves the site. Point it home.
	 *
	 * @internal
	 */
	public function _filter_login_headerurl( $url ) {
		return $this->is_login_enabled() ? home_url( '/' ) : $url;
	}

	/**
	 * @internal
	 */
	public function _filter_login_headertext( $text ) {
		if ( ! $this->is_login_enabled() ) {
			return $text;
		}
		$name = get_bloginfo( 'name', 'display' );
		return $name ? $name : $text;
	}

}
