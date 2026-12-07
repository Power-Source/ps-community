<?php
// Run with wp eval-file on a test site.
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'CPC_Upfront' ) ) {
	throw new RuntimeException( 'PS Community Upfront integration is not available.' );
}
function cpc_upfront_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}
$original_shortcodes = $GLOBALS['shortcode_tags'];
$calls = array();
try {
	foreach ( CPC_Upfront::types() as $kind => $type ) {
		add_shortcode( $type['shortcode'], function( $atts, $content, $tag ) use ( &$calls ) {
			$calls[] = array( $tag, $atts );
			echo '<span>before</span>';
			return '<span>native</span>';
		} );
	}
	foreach ( CPC_Upfront::types() as $kind => $type ) {
		$preview = CPC_Upfront::preview( $kind, '10' );
		cpc_upfront_assert( strpos( $preview, '<div class="upfront-community-preview" inert>' ) === 0 &&
			strpos( $preview, '<span>before</span><span>native</span>' ) !== false,
			'Preview must use real native markup including echoed content, inside an inert wrapper: ' . $kind );
		$preview_call = end( $calls );
		$html = CPC_Upfront::render( $kind, '10' );
		cpc_upfront_assert( '<span>before</span><span>native</span>' === $html, 'Native output must include echoed markup: ' . $kind );
		$call = end( $calls );
		cpc_upfront_assert( $preview_call === $call, 'Preview and website must use identical native attributes: ' . $kind );
		cpc_upfront_assert( $call[0] === $type['shortcode'], 'Incorrect native shortcode: ' . $kind );
		if ( $type['attribute'] ) {
			cpc_upfront_assert( isset( $call[1][ $type['attribute'] ] ) && $call[1][ $type['attribute'] ] === '10', 'Incorrect native count: ' . $kind );
		} else {
			cpc_upfront_assert( empty( $call[1] ), 'Profile must not receive an unrelated count.' );
		}
		CPC_Upfront::render( $kind, 'default' );
		$call = end( $calls );
		cpc_upfront_assert( empty( $call[1] ), 'Plugin default must leave native attributes unset: ' . $kind );
		cpc_upfront_assert( is_wp_error( CPC_Upfront::render( $kind, '10" bad="1' ) ), 'Invalid settings must be rejected: ' . $kind );
		$server = 'CPC_Upfront_' . ucfirst( $kind ) . '_Presets_Server';
		$instance = $server::get_instance();
		cpc_upfront_assert( $instance->get_model_type() === $type['model'] && count( $instance->get_presets() ) >= 3, 'Native presets missing: ' . $kind );
	}
	foreach ( CPC_Upfront::types() as $kind => $type ) {
		remove_shortcode( $type['shortcode'] );
		cpc_upfront_assert( is_wp_error( CPC_Upfront::render( $kind ) ), 'An unavailable shortcode must be reported: ' . $kind );
		cpc_upfront_assert( is_wp_error( CPC_Upfront::preview( $kind ) ) === ! function_exists( $type['callback'] ),
			'AJAX previews must use native callbacks when frontend-only shortcode registration is unavailable: ' . $kind );
	}
	$member_shortcode = CPC_Upfront::types()['members']['shortcode'];
	add_shortcode( $member_shortcode, static function() {
		return '<style>.cpc-member-card{color:red}</style><div id="metadata" style="display:none">Hidden data</div><form class="cpc-members-search"><input name="member" value="Real"><button onclick="bad()">Suche</button></form><article class="cpc-member-card">Real member</article><script>bad()</script>';
	} );
	$preview = CPC_Upfront::preview( 'members', '5' );
	cpc_upfront_assert( strpos( $preview, '<form class="cpc-members-search">' ) !== false &&
		strpos( $preview, 'value="Real"' ) !== false && strpos( $preview, '<style>' ) !== false &&
		strpos( $preview, '<article class="cpc-member-card">Real member</article>' ) !== false,
		'Preview must preserve native form, card and style markup rather than replacing it with dummy UI.' );
	cpc_upfront_assert( strpos( $preview, 'onclick' ) === false && strpos( $preview, 'bad()' ) === false,
		'Preview must not execute native scripts or event handlers.' );
	cpc_upfront_assert( strpos( $preview, 'style="display:none"' ) !== false,
		'Native hidden metadata must remain hidden in the editor.' );
	cpc_upfront_assert( is_wp_error( CPC_Upfront::preview( 'members', 'invalid' ) ), 'Live previews must validate count settings.' );
	remove_shortcode( $member_shortcode );
	cpc_upfront_assert( is_wp_error( CPC_Upfront::render( 'unknown' ) ), 'Unknown element must be rejected.' );
	$method = new ReflectionMethod( 'CPC_Upfront', 'layout_types' );
	$method->setAccessible( true );
	$layout = array( 'regions' => array( array( 'modules' => array( array( 'objects' => array(
		array( 'properties' => array( array( 'name' => 'type', 'value' => 'CpcProfileModel' ) ) ),
		array( 'properties' => array( array( 'name' => 'type', 'value' => 'CpcGroupsModel' ) ) ),
	) ) ) ) ) );
	cpc_upfront_assert( $method->invoke( null, $layout ) === array( 'profile' => true, 'groups' => true ), 'Nested community elements must be detected for assets.' );
	cpc_upfront_assert( $method->invoke( null, array( 'regions' => array() ) ) === array(), 'Unrelated layouts must not load community assets.' );
	$objects = array();
	foreach ( CPC_Upfront::types() as $type ) {
		$objects[] = array( 'properties' => array( array( 'name' => 'type', 'value' => $type['model'] ) ) );
	}
	$layout = array( 'regions' => array( array( 'modules' => array( array( 'objects' => $objects ) ) ) ) );
	$layout_fixture = new class( $layout ) {
		private $data;
		public function __construct( $data ) { $this->data = $data; }
		public function to_php() { return $this->data; }
	};
	$instance_property = new ReflectionProperty( 'Upfront_Output', '_instance' );
	$instance_property->setAccessible( true );
	$original_instance = $instance_property->getValue();
	$instance_property->setValue( null, new Upfront_Output( $layout_fixture, null ) );
	try {
		ob_start();
		CPC_Upfront::enqueue_assets();
		$output = ob_get_clean();
		cpc_upfront_assert( $output === '', 'Early asset loading must not emit the avatar dialog.' );
		cpc_upfront_assert( wp_style_is( 'community-upfront', 'enqueued' ), 'Community styling must load before output.' );
		if ( function_exists( 'cpc_members_directory' ) ) {
			cpc_upfront_assert( wp_style_is( 'cpc-members-css', 'enqueued' ), 'Member directory styling must load before output.' );
		}
		if ( function_exists( 'cpc_friends_init' ) ) {
			cpc_upfront_assert( wp_script_is( 'cpc-friendship-js', 'enqueued' ), 'Friendship actions must load before output.' );
		}
		if ( function_exists( 'cpc_activity_init' ) ) {
			cpc_upfront_assert( wp_style_is( 'cpc-activity-css', 'enqueued' ) && wp_script_is( 'cpc-activity-js', 'enqueued' ), 'Activity assets must load before output.' );
		}
		if ( function_exists( 'cpc_groups_init' ) ) {
			cpc_upfront_assert( wp_style_is( 'cpc-groups-css', 'enqueued' ) && wp_script_is( 'cpc-groups-js', 'enqueued' ), 'Group assets must load before output.' );
		}
		if ( function_exists( 'cpc_friends_init' ) && function_exists( 'cpc_members_directory' ) ) {
			$member_layout = array( 'regions' => array( array( 'modules' => array( array( 'objects' => array( $objects[0] ) ) ) ) ) );
			$instance_property->setValue( null, new Upfront_Output( new class( $member_layout ) {
				private $data;
				public function __construct( $data ) { $this->data = $data; }
				public function to_php() { return $this->data; }
			}, null ) );
			wp_dequeue_script( 'cpc-friendship-js' );
			CPC_Upfront::enqueue_assets();
			cpc_upfront_assert( wp_script_is( 'cpc-friendship-js', 'enqueued' ), 'A standalone member directory must load friendship actions.' );
		}
	} finally {
		$instance_property->setValue( null, $original_instance );
	}
	echo "PS Community Upfront integration: OK\n";
} finally {
	$GLOBALS['shortcode_tags'] = $original_shortcodes;
}
