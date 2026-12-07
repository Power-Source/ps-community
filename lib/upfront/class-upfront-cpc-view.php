<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class Upfront_CpcView extends Upfront_Object {
	public static function default_properties() {
		return CPC_Upfront::defaults( static::KIND );
	}

	public function get_markup() {
		$html = CPC_Upfront::is_editor()
			? CPC_Upfront::preview( static::KIND, $this->_get_property( 'community_limit' ) )
			: CPC_Upfront::render( static::KIND, $this->_get_property( 'community_limit' ) );
		if ( is_wp_error( $html ) ) {
			$html = '<p role="status">' . esc_html( $html->get_error_message() ) . '</p>';
		}
		return '<div class="upfront-community-content upfront-community-' . static::KIND . '-content">' . $html . '</div>';
	}
}
class Upfront_CpcMembersView extends Upfront_CpcView { const KIND = 'members'; }
class Upfront_CpcProfileView extends Upfront_CpcView { const KIND = 'profile'; }
class Upfront_CpcActivityView extends Upfront_CpcView { const KIND = 'activity'; }
class Upfront_CpcGroupsView extends Upfront_CpcView { const KIND = 'groups'; }
class Upfront_CpcFriendsView extends Upfront_CpcView { const KIND = 'friends'; }
