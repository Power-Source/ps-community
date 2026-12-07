<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CPC_Upfront {
	public static function register() {
		require_once __DIR__ . '/class-upfront-cpc-view.php';
		require_once __DIR__ . '/class-cpc-upfront-presets-server.php';
		foreach ( array( 'Members', 'Profile', 'Activity', 'Groups', 'Friends' ) as $kind ) {
			$server = 'CPC_Upfront_' . $kind . '_Presets_Server';
			$server::serve();
		}
		upfront_add_layout_editor_entity( 'community-upfront', plugins_url( 'element.js', __FILE__ ) . '?ver=' . filemtime( __DIR__ . '/element.js' ) );
		add_filter( 'upfront_data', array( __CLASS__, 'add_data' ) );
		add_filter( 'upfront_l10n', array( __CLASS__, 'add_l10n' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ), 20 );
		add_action( 'wp_ajax_cpc_upfront_preview', array( __CLASS__, 'ajax_preview' ) );
	}

	public static function types() {
		return array(
			'members' => array( 'label' => __( 'Mitglieder', 'cp-community' ), 'model' => 'CpcMembersModel', 'view' => 'CpcMembersView', 'shortcode' => CPC_PREFIX . '-members-directory', 'callback' => 'cpc_members_directory', 'attribute' => 'per_page' ),
			'profile' => array( 'label' => __( 'Profil', 'cp-community' ), 'model' => 'CpcProfileModel', 'view' => 'CpcProfileView', 'shortcode' => CPC_PREFIX . '-activity-page', 'callback' => 'cpc_activity_page', 'attribute' => '' ),
			'activity' => array( 'label' => __( 'Aktivitäten', 'cp-community' ), 'model' => 'CpcActivityModel', 'view' => 'CpcActivityView', 'shortcode' => CPC_PREFIX . '-activity-wall', 'callback' => 'cpc_activity_wall', 'attribute' => 'page_size' ),
			'groups' => array( 'label' => __( 'Gruppen', 'cp-community' ), 'model' => 'CpcGroupsModel', 'view' => 'CpcGroupsView', 'shortcode' => 'cpc-groups', 'callback' => 'cpc_groups_list', 'attribute' => 'limit' ),
			'friends' => array( 'label' => __( 'Freunde', 'cp-community' ), 'model' => 'CpcFriendsModel', 'view' => 'CpcFriendsView', 'shortcode' => CPC_PREFIX . '-friends', 'callback' => 'cpc_friends', 'attribute' => 'count' ),
		);
	}

	public static function defaults( $kind ) {
		$type = self::types()[ $kind ];
		return array(
			'id_slug' => 'community-' . $kind, 'type' => $type['model'], 'view_class' => $type['view'],
			'class' => 'c24 upfront-community-object', 'has_settings' => 1,
			'plugin_element' => 'PS Community', 'element_label' => $type['label'],
			'preset' => 'default', 'usingNewAppearance' => true, 'community_kind' => $kind,
			'community_limit' => 'default',
		);
	}

	public static function preview( $kind, $limit = 'default' ) {
		$html = self::render( $kind, $limit, true );
		if ( is_wp_error( $html ) ) {
			return $html;
		}
		$allowed = wp_kses_allowed_html( 'post' );
		$attributes = array_fill_keys( array(
			'class', 'id', 'style', 'name', 'type', 'value', 'placeholder', 'title',
			'for', 'rows', 'cols', 'checked', 'selected', 'multiple', 'required',
			'disabled', 'readonly', 'min', 'max', 'step', 'maxlength', 'size',
			'role', 'aria-*', 'data-*', 'method', 'action', 'autocomplete',
		), true );
		foreach ( array( 'form', 'input', 'textarea', 'button', 'select', 'option', 'optgroup', 'label', 'fieldset', 'legend' ) as $tag ) {
			$allowed[ $tag ] = $attributes;
		}
		$allowed['style'] = array( 'id' => true, 'type' => true );
		$html = preg_replace( '#<script\b[^>]*>.*?</script\s*>#is', '', $html );
		$native_styles = static function( $properties ) {
			return array_unique( array_merge( $properties, array( 'display', 'position' ) ) );
		};
		add_filter( 'safe_style_css', $native_styles );
		try {
			$html = wp_kses( $html, $allowed );
		} finally {
			remove_filter( 'safe_style_css', $native_styles );
		}
		return '<div class="upfront-community-preview" inert>' . $html . '</div>';
	}

	public static function ajax_preview() {
		check_ajax_referer( 'cpc_upfront_preview', 'nonce' );
		if ( ! Upfront_Permissions::current( Upfront_Permissions::BOOT ) ) {
			wp_send_json_error( array( 'message' => __( 'Kein Zugriff auf die Community-Vorschau.', 'cp-community' ) ), 403 );
		}
		$json = isset( $_POST['options'] ) && is_string( $_POST['options'] ) ? wp_unslash( $_POST['options'] ) : '';
		$options = json_decode( $json, true );
		if ( ! is_array( $options ) || ! isset( $options['community_kind'], $options['community_limit'] ) || ! is_string( $options['community_kind'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Die Community-Einstellungen sind ungültig.', 'cp-community' ) ), 400 );
		}
		$html = self::preview( $options['community_kind'], $options['community_limit'] );
		if ( is_wp_error( $html ) ) {
			wp_send_json_error( array( 'message' => $html->get_error_message() ), 400 );
		}
		wp_send_json_success( array( 'html' => $html ) );
	}

	public static function add_data( $data ) {
		$types = array();
		foreach ( self::types() as $kind => $type ) {
			$types[ $kind ] = array(
				'label' => $type['label'], 'defaults' => self::defaults( $kind ),
				'has_limit' => ! empty( $type['attribute'] ),
			);
		}
		$data['community_upfront'] = array(
			'types' => $types,
			'nonce' => wp_create_nonce( 'cpc_upfront_preview' ),
			'style_template' => plugins_url( 'preset-style.html', __FILE__ ) . '?ver=' . filemtime( __DIR__ . '/preset-style.html' ),
		);
		return $data;
	}

	public static function add_l10n( $strings ) {
		$strings['community_upfront'] = array(
			'limit' => __( 'Anzahl', 'cp-community' ), 'default' => __( 'Plugin-Einstellung', 'cp-community' ),
			'appearance' => __( 'Darstellung', 'cp-community' ), 'colors' => __( 'Farben', 'cp-community' ),
			'background' => __( 'Hintergrund', 'cp-community' ), 'text' => __( 'Text', 'cp-community' ),
			'cards' => __( 'Karten und Bereiche', 'cp-community' ), 'accent' => __( 'Links und Buttons', 'cp-community' ),
			'button_text' => __( 'Button-Text', 'cp-community' ), 'typography' => __( 'Schrift', 'cp-community' ),
			'container' => __( 'Inhaltsbereich', 'cp-community' ), 'fields' => __( 'Eingabefelder', 'cp-community' ),
			'loading' => __( 'Community-Inhalte werden geladen …', 'cp-community' ),
			'error' => __( 'Die Community-Inhalte konnten nicht geladen werden.', 'cp-community' ),
		);
		return $strings;
	}

	public static function is_editor() {
		return ( ! empty( $_GET['editmode'] ) || apply_filters( 'upfront-load-editor-dependencies', false ) )
			&& Upfront_Permissions::current( Upfront_Permissions::BOOT );
	}

	public static function render( $kind, $limit = 'default', $preview = false ) {
		$types = self::types();
		if ( ! isset( $types[ $kind ] ) ) {
			return new WP_Error( 'cpc_upfront_type', __( 'Dieses Community-Element ist nicht verfügbar.', 'cp-community' ) );
		}
		$type = $types[ $kind ];
		$registered = shortcode_exists( $type['shortcode'] );
		if ( ! $registered && ( ! $preview || ! function_exists( $type['callback'] ) ) ) {
			return new WP_Error( 'cpc_upfront_disabled', __( 'Das zugehörige Community-Modul ist nicht aktiv.', 'cp-community' ) );
		}
		if ( ! is_string( $limit ) || ! in_array( $limit, array( 'default', '5', '10', '20', '30', '50' ), true ) ) {
			return new WP_Error( 'cpc_upfront_limit', __( 'Die Anzahl im Community-Element ist ungültig.', 'cp-community' ) );
		}
		$shortcode = '[' . $type['shortcode'];
		$attributes = array();
		if ( $type['attribute'] && 'default' !== $limit ) {
			$shortcode .= ' ' . $type['attribute'] . '="' . $limit . '"';
			$attributes[ $type['attribute'] ] = $limit;
		}
		$shortcode .= ']';
		ob_start();
		try {
			// Native shortcodes are only registered on frontend requests, not admin-ajax.
			$html = $registered ? do_shortcode( $shortcode ) : call_user_func( $type['callback'], $attributes );
		} finally {
			$before = ob_get_clean();
		}
		return $before . $html;
	}

	private static function layout_types( $node ) {
		$found = array();
		if ( ! is_array( $node ) ) {
			return $found;
		}
		if ( isset( $node['properties'] ) ) {
			$model = upfront_get_property_value( 'type', $node );
			foreach ( self::types() as $kind => $type ) {
				if ( $type['model'] === $model ) {
					$found[ $kind ] = true;
				}
			}
		}
		foreach ( array( 'regions', 'modules', 'objects' ) as $key ) {
			foreach ( isset( $node[ $key ] ) && is_array( $node[ $key ] ) ? $node[ $key ] : array() as $child ) {
				$found += self::layout_types( $child );
			}
		}
		return $found;
	}

	public static function enqueue_assets() {
		if ( self::is_editor() ) {
			foreach ( array(
				'cpc-members-css' => '../../members/cpc_members.css',
				'cpc-activity-css' => '../../activity/cpc_activity.css',
				'cpc-groups-css' => '../../groups/cpc_groups.css',
				'cpc-friends' => '../../friendships/cpc_friends.css',
				'cpc-usermeta-css' => '../../usermeta/cpc_usermeta.css',
			) as $handle => $file ) {
				wp_enqueue_style( $handle, plugins_url( $file, __FILE__ ), array(), filemtime( __DIR__ . '/' . $file ) );
			}
			wp_enqueue_style( 'community-upfront', plugins_url( 'element.css', __FILE__ ), array(), filemtime( __DIR__ . '/element.css' ) );
			return;
		}
		$types = self::layout_types( Upfront_Output::get_layout_data() );
		if ( ! $types ) {
			return;
		}
		if ( ( isset( $types['activity'] ) || isset( $types['profile'] ) ) && function_exists( 'cpc_activity_init' ) ) {
			cpc_activity_init();
		}
		if ( isset( $types['profile'] ) && function_exists( 'cpc_usermeta_init' ) ) {
			cpc_usermeta_init();
		}
		if ( ( isset( $types['members'] ) || isset( $types['profile'] ) || isset( $types['friends'] ) ) && function_exists( 'cpc_friends_init' ) ) {
			cpc_friends_init();
		}
		if ( isset( $types['groups'] ) && function_exists( 'cpc_groups_init' ) ) {
			cpc_groups_init();
		}
		if ( isset( $types['members'] ) && function_exists( 'cpc_members_directory' ) ) {
			wp_enqueue_style( 'cpc-members-css', plugins_url( '../../members/cpc_members.css', __FILE__ ), array(), '1.0.0' );
		}
		if ( isset( $types['profile'] ) && function_exists( 'cpc_avatar_init' ) ) {
			wp_enqueue_style( 'user-avatar', plugins_url( '../../avatar/user-avatar.css', __FILE__ ), array(), filemtime( __DIR__ . '/../../avatar/user-avatar.css' ) );
			wp_enqueue_style( 'imgareaselect' );
			wp_enqueue_style( 'psource-modal', plugins_url( '../../assets/psource-ui/modal/psource-modal.css', __FILE__ ) );
			wp_enqueue_script( 'cpc-avatar-js', plugins_url( '../../avatar/cpc_avatar.js', __FILE__ ), array( 'jquery' ) );
			wp_enqueue_script( 'imgareaselect' );
			wp_enqueue_script( 'psource-modal', plugins_url( '../../assets/psource-ui/modal/psource-modal.js', __FILE__ ), array(), false, true );
		}
		if ( isset( $types['activity'] ) ) {
			remove_filter( 'the_content', 'cpc_activity_wall_render_page_content', 25 );
		}
		wp_enqueue_style( 'community-upfront', plugins_url( 'element.css', __FILE__ ), array(), filemtime( __DIR__ . '/element.css' ) );
	}
}
