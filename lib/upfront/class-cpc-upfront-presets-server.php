<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! class_exists( 'Upfront_Plugin_Presets_Server' ) ) {
	require_once Upfront::get_root_dir() . '/library/servers/class_upfront_plugin_presets_server.php';
}

abstract class CPC_Upfront_Presets_Server extends Upfront_Plugin_Presets_Server {
	public function get_element_name() { return 'community_' . static::KIND; }
	public function get_model_type() { return CPC_Upfront::types()[ static::KIND ]['model']; }
	protected function get_style_template_path() { return __DIR__ . '/preset-style.html'; }
	public static function get_preset_defaults() {
		return array(
			'id' => 'default', 'name' => __( 'Standard', 'cp-community' ), 'community_kind' => static::KIND,
			'bgcolor' => '#ffffff', 'color' => '#333333', 'card_bg' => '#f4f8fc',
			'accent' => '#2271b1', 'button_color' => '#ffffff',
			'fontface' => '', 'fontstyle' => '', 'fontstyle_weight' => '', 'fontstyle_style' => '', 'fontsize' => '', 'lineheight' => '',
			'useborder' => 'yes', 'borderwidth' => 1, 'bordertype' => 'solid', 'bordercolor' => '#dce3eb',
			'useradius' => 'yes', 'borderradiuslock' => true, 'radius' => 4, 'radius_number' => 4,
			'borderradius1' => 4, 'borderradius2' => 4, 'borderradius3' => 4, 'borderradius4' => 4, 'preset_style' => '',
		);
	}
	protected function get_bundled_presets() {
		return array(
			array( 'id' => 'default', 'name' => __( 'Standard', 'cp-community' ) ),
			array( 'id' => 'light', 'name' => __( 'Hell', 'cp-community' ), 'bgcolor' => '#f4f8fc', 'color' => '#203245', 'card_bg' => '#ffffff', 'accent' => '#057f99' ),
			array( 'id' => 'dark', 'name' => __( 'Dunkel', 'cp-community' ), 'bgcolor' => '#202a35', 'color' => '#edf3f9', 'card_bg' => '#334a62', 'accent' => '#66bdda', 'button_color' => '#102334', 'bordercolor' => '#40556a' ),
		);
	}
	public function get_presets() {
		$presets = parent::get_presets();
		foreach ( $presets as &$preset ) {
			$preset['community_kind'] = static::KIND;
		}
		unset( $preset );
		return $presets;
	}
}
class CPC_Upfront_Members_Presets_Server extends CPC_Upfront_Presets_Server { const KIND = 'members'; }
class CPC_Upfront_Profile_Presets_Server extends CPC_Upfront_Presets_Server { const KIND = 'profile'; }
class CPC_Upfront_Activity_Presets_Server extends CPC_Upfront_Presets_Server { const KIND = 'activity'; }
class CPC_Upfront_Groups_Presets_Server extends CPC_Upfront_Presets_Server { const KIND = 'groups'; }
class CPC_Upfront_Friends_Presets_Server extends CPC_Upfront_Presets_Server { const KIND = 'friends'; }
