<?php
/**
 * WordPress admin: details for one pagers, videos and events, the "Source" column that tells WordPress content
 * from HubSpot content, and the notice shown when someone opens content that is managed in HubSpot.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function pl_is_from_hubspot( $post_id ) {
	return 'hubspot' === get_post_meta( $post_id, '_pl_source', true );
}

/* ------------------------------------------------------------------ detail boxes */

add_action(
	'add_meta_boxes',
	function () {
		add_meta_box( 'pl-item', 'One pager or video', 'pl_box_item', 'pl_item', 'normal', 'high' );
		add_meta_box( 'pl-event', 'Event details', 'pl_box_event', 'pl_event', 'normal', 'high' );
		add_meta_box( 'pl-post', 'Resources library', 'pl_box_post', 'post', 'side', 'default' );
	}
);

function pl_box_post( $post ) {
	wp_nonce_field( 'pl_details_' . $post->ID, 'pl_details_nonce' );
	echo '<p><label><input type="checkbox" name="pl_featured" value="1" ' . checked( '1', (string) get_post_meta( $post->ID, '_pl_featured', true ), false ) . '> Show first in the library</label></p>';
	echo '<p class="description">Choose one category to set the type: Blog, News, Case Study or Planning Guide. The summary on the library card is the Excerpt; the picture is the Featured image.</p>';
}

function pl_box_item( $post ) {
	wp_nonce_field( 'pl_details_' . $post->ID, 'pl_details_nonce' );
	$type = 'video' === get_post_meta( $post->ID, '_pl_item_type', true ) ? 'video' : 'one-pager';
	$link = (string) get_post_meta( $post->ID, '_pl_link', true );
	wp_enqueue_media();
	?>
	<table class="form-table" role="presentation">
	<tr><th scope="row">Type</th><td>
		<label><input type="radio" name="pl_item_type" value="one-pager" <?php checked( $type, 'one-pager' ); ?>> One pager (a file visitors download)</label><br>
		<label><input type="radio" name="pl_item_type" value="video" <?php checked( $type, 'video' ); ?>> Video (plays on the page)</label>
	</td></tr>
	<tr><th scope="row"><label for="pl_link">File or video address</label></th><td>
		<input type="url" class="large-text" id="pl_link" name="pl_link" value="<?php echo esc_attr( $link ); ?>" placeholder="https://">
		<p><button type="button" class="button" id="pl-pick-file">Choose a file from the media library</button></p>
		<p class="description">One pager: the PDF&rsquo;s address. Video: the YouTube address, for example https://www.youtube.com/watch?v=...</p>
	</td></tr>
	<tr><th scope="row">Library</th><td><label><input type="checkbox" name="pl_featured" value="1" <?php checked( '1', (string) get_post_meta( $post->ID, '_pl_featured', true ) ); ?>> Show first in the library</label>
		<p class="description">The summary on the card is the Excerpt; the picture is the Featured image (a video without one uses its YouTube picture).</p></td></tr>
	</table>
	<script>
	document.getElementById("pl-pick-file").addEventListener("click", function () {
		if (!window.wp || !wp.media) return;
		var frame = wp.media({ title: "Choose a file", multiple: false, button: { text: "Use this file" } });
		frame.on("select", function () { document.getElementById("pl_link").value = frame.state().get("selection").first().toJSON().url; });
		frame.open();
	});
	</script>
	<?php
}

function pl_box_event( $post ) {
	wp_nonce_field( 'pl_details_' . $post->ID, 'pl_details_nonce' );
	$m      = function ( $k ) use ( $post ) {
		return (string) get_post_meta( $post->ID, $k, true );
	};
	$status = strtolower( $m( '_pl_ev_status' ) );
	$day    = function ( $v ) {
		return substr( $v, 0, 10 );
	};
	?>
	<table class="form-table" role="presentation">
	<tr><th scope="row"><label for="pl_ev_type">Type</label></th><td><input type="text" class="regular-text" id="pl_ev_type" name="pl_ev_type" value="<?php echo esc_attr( $m( '_pl_ev_type' ) ); ?>" list="pl-ev-types" placeholder="Event">
		<datalist id="pl-ev-types"><option value="Event"><option value="Webinar"><option value="Conference"><option value="Campaign"></datalist></td></tr>
	<tr><th scope="row"><label for="pl_ev_location">Where</label></th><td><input type="text" class="regular-text" id="pl_ev_location" name="pl_ev_location" value="<?php echo esc_attr( $m( '_pl_ev_location' ) ); ?>" placeholder="City and venue, or Online"></td></tr>
	<tr><th scope="row">When</th><td>
		<label>From <input type="date" name="pl_ev_start" value="<?php echo esc_attr( $day( $m( '_pl_ev_start' ) ) ); ?>"></label>
		&nbsp; <label>to <input type="date" name="pl_ev_end" value="<?php echo esc_attr( $day( $m( '_pl_ev_end' ) ) ); ?>"></label>
		<p class="description">Leave the second date empty for a one day event.</p></td></tr>
	<tr><th scope="row"><label for="pl_ev_status">Status</label></th><td><select id="pl_ev_status" name="pl_ev_status">
		<?php foreach ( array( '' => 'Upcoming', 'live' => 'Live now', 'past' => 'Past', 'hidden' => 'Hidden (not on the site)' ) as $v => $label ) : ?>
			<option value="<?php echo esc_attr( $v ); ?>" <?php selected( $status, $v ); ?>><?php echo esc_html( $label ); ?></option>
		<?php endforeach; ?>
		</select> &nbsp; <label><input type="checkbox" name="pl_featured" value="1" <?php checked( '1', $m( '_pl_featured' ) ); ?>> Feature at the top of the Events page</label></td></tr>
	<tr><th scope="row"><label for="pl_ev_form_id">Registration form</label></th><td>
		<input type="text" class="regular-text code" id="pl_ev_form_id" name="pl_ev_form_id" value="<?php echo esc_attr( $m( '_pl_ev_form_id' ) ); ?>" placeholder="HubSpot form ID (GUID)">
		&nbsp; <label>Button: <input type="text" name="pl_ev_button" value="<?php echo esc_attr( $m( '_pl_ev_button' ) ); ?>" placeholder="Register"></label>
		<p class="description">Paste the ID of the HubSpot form that should receive registrations for this event. Leave empty for an event without registration. Past events never show the form.</p></td></tr>
	</table>
	<p class="description">The short summary under the title is the Excerpt; the picture is the Featured image; the description is the main text above.</p>
	<?php
}

add_action(
	'save_post',
	function ( $post_id, $post ) {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( empty( $_POST['pl_details_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['pl_details_nonce'] ) ), 'pl_details_' . $post_id ) || ! current_user_can( 'edit_post', $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$text = function ( $k ) {
			return isset( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		};
		update_post_meta( $post_id, '_pl_featured', empty( $_POST['pl_featured'] ) ? '' : '1' );
		if ( 'pl_item' === $post->post_type ) {
			update_post_meta( $post_id, '_pl_item_type', 'video' === $text( 'pl_item_type' ) ? 'video' : 'one-pager' );
			update_post_meta( $post_id, '_pl_link', wp_slash( esc_url_raw( $text( 'pl_link' ), array( 'http', 'https' ) ) ) );
		}
		if ( 'pl_event' === $post->post_type ) {
			$date = function ( $k ) use ( $text ) {
				return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $text( $k ) ) ? $text( $k ) : '';
			};
			$status = strtolower( $text( 'pl_ev_status' ) );
			update_post_meta( $post_id, '_pl_ev_type', wp_slash( $text( 'pl_ev_type' ) ) );
			update_post_meta( $post_id, '_pl_ev_location', wp_slash( $text( 'pl_ev_location' ) ) );
			update_post_meta( $post_id, '_pl_ev_start', $date( 'pl_ev_start' ) );
			update_post_meta( $post_id, '_pl_ev_end', $date( 'pl_ev_end' ) );
			update_post_meta( $post_id, '_pl_ev_status', in_array( $status, array( 'live', 'past', 'hidden' ), true ) ? $status : '' );
			update_post_meta( $post_id, '_pl_ev_button', wp_slash( $text( 'pl_ev_button' ) ) );
			update_post_meta( $post_id, '_pl_ev_form_id', pl_is_guid( $text( 'pl_ev_form_id' ) ) ? strtolower( $text( 'pl_ev_form_id' ) ) : '' );
		}
	},
	10,
	2
);

/* ------------------------------------------------------------------ where content comes from */

foreach ( array( 'post', 'pl_item', 'pl_event' ) as $pl_type ) {
	add_filter(
		'manage_' . $pl_type . '_posts_columns',
		function ( $cols ) {
			$out = array();
			foreach ( $cols as $k => $v ) {
				$out[ $k ] = $v;
				if ( 'title' === $k ) {
					$out['pl_source'] = 'Source';
				}
			}
			return $out;
		}
	);
	add_action(
		'manage_' . $pl_type . '_posts_custom_column',
		function ( $col, $post_id ) {
			if ( 'pl_source' === $col ) {
				echo pl_is_from_hubspot( $post_id ) ? '<span style="color:#c9501c;font-weight:600">HubSpot</span>' : ( pl_is_linked_to_hubspot( $post_id ) ? 'WordPress <span style="color:#646970">(also in HubSpot)</span>' : 'WordPress' );
			}
		},
		10,
		2
	);
}

add_filter(
	'display_post_states',
	function ( $states, $post ) {
		if ( pl_is_from_hubspot( $post->ID ) && ! pl_opt( 'push_enabled' ) ) {
			$states['pl_hs'] = 'Managed in HubSpot';
		}
		return $states;
	},
	10,
	2
);

function pl_is_linked_to_hubspot( $post_id ) {
	return '' !== (string) get_post_meta( $post_id, '_pl_hs_id', true );
}

function pl_hubspot_notice_text() {
	if ( pl_opt( 'push_enabled' ) ) {
		return 'This content also lives in HubSpot. What you save here is sent to HubSpot at the next sync. If it is changed in both places before a sync, the newest change is kept.';
	}
	return 'This content is managed in HubSpot. Edit it there: changes made here are replaced the next time the site syncs with HubSpot.';
}

add_action(
	'admin_notices',
	function () {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'post' === $screen->base && isset( $_GET['post'] ) && ( pl_is_from_hubspot( (int) $_GET['post'] ) || ( pl_opt( 'push_enabled' ) && pl_is_linked_to_hubspot( (int) $_GET['post'] ) ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-warning"><p><strong>' . esc_html( pl_hubspot_notice_text() ) . '</strong></p></div>';
		}
	}
);

add_action(
	'enqueue_block_editor_assets',
	function () {
		$post = get_post();
		if ( $post && ( pl_is_from_hubspot( $post->ID ) || ( pl_opt( 'push_enabled' ) && pl_is_linked_to_hubspot( $post->ID ) ) ) ) {
			wp_add_inline_script(
				'wp-edit-post',
				'wp.domReady(function(){wp.data.dispatch("core/notices").createWarningNotice(' . wp_json_encode( pl_hubspot_notice_text() ) . ',{isDismissible:false,id:"pl-hubspot"});});'
			);
		}
	}
);

// One line of help on the three list screens, so a new editor knows where things go.
add_action(
	'admin_notices',
	function () {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit' !== $screen->base ) {
			return;
		}
		$help = array(
			'post'     => 'Articles appear in the Resources library on the site as soon as they are published. Pick one category (Blog, News, Case Study, Planning Guide) to set the type.',
			'pl_item'  => 'One pagers and videos appear in the Resources library. Add the file or YouTube address in the details box.',
			'pl_event' => 'Events appear on the Events page. Set the date, place and status in the details box.',
		);
		if ( isset( $help[ $screen->post_type ] ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html( $help[ $screen->post_type ] ) . ( pl_opt( 'hs_token' ) ? ( pl_opt( 'push_enabled' ) ? ' Two-way sync is on: what you publish or change here is also saved to HubSpot.' : ' Entries marked HubSpot are published from HubSpot and are edited there.' ) : '' ) . '</p></div>';
		}
	}
);
