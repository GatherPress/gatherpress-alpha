<?php
/**
 * Template for fixing breaking changes in GatherPress Alpha.
 *
 * This template provides UI elements and JavaScript functionality to fix breaking changes
 * specific to GatherPress when using GatherPress Alpha.
 *
 * @package GatherPress_Alpha
 */

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

$gatherpress_alpha_last_version = get_option( 'gatherpress_alpha_last_version', null );

// Earlier builds could store an empty version when another plugin's headers hid
// ours; every fix still counts as pending then, so say it has not run.
if ( '' === $gatherpress_alpha_last_version ) {
	$gatherpress_alpha_last_version = null;
}

// Setup answers this so the badges match the pending notice.
$gatherpress_alpha_is_pending = array( GatherPress_Alpha\Setup::get_instance(), 'is_fix_pending' );

/**
 * Renders the Applied/Pending badge for a version's fix.
 *
 * @param bool $gatherpress_alpha_pending Whether the fix is pending.
 * @return void
 */
$gatherpress_alpha_badge = static function ( bool $gatherpress_alpha_pending ): void {
	if ( $gatherpress_alpha_pending ) {
		echo '<span style="background: #f0b849; color: #1d2327; font-size: 0.75em; font-weight: 600; padding: 2px 8px; border-radius: 10px; margin-left: 8px; vertical-align: middle;">' . esc_html__( 'Pending', 'gatherpress-alpha' ) . '</span>';
	} else {
		echo '<span style="background: #00a32a; color: #fff; font-size: 0.75em; font-weight: 600; padding: 2px 8px; border-radius: 10px; margin-left: 8px; vertical-align: middle;">' . esc_html__( 'Applied', 'gatherpress-alpha' ) . '</span>';
	}
};
?>

<style>
	.gatherpress-saving {
		display: none;
		align-items: center;
	}
	.gatherpress-saving.gatherpress-is-saving {
		display: flex;
	}
	.gatherpress-saving .spinner {
		float: none;
	}
	.gatherpress-message {
		font-weight: bold;
	}
	.gatherpress-alpha-version {
		background: #f9f9f9;
		border-left: 4px solid #0073aa;
		padding: 12px;
		margin: 16px 0;
	}
	.gatherpress-alpha-version > summary {
		cursor: pointer;
		font-size: 1.05em;
		font-weight: 600;
	}
	.gatherpress-alpha-version ul {
		margin-left: 20px;
		list-style: disc;
	}
</style>
<h2>
	<?php esc_html_e( 'Compatibility Updates', 'gatherpress-alpha' ); ?>
</h2>
<p class="description">
	<?php esc_html_e( 'Automatically update your site to handle breaking changes between GatherPress versions.', 'gatherpress-alpha' ); ?>
</p>
<div style="background: #e8f4f8; border-left: 4px solid #2271b1; padding: 10px; margin: 16px 0;">
	<p style="margin: 0;">
		<strong><?php esc_html_e( 'Developers:', 'gatherpress-alpha' ); ?></strong> <?php esc_html_e( 'You can also run these updates via WP-CLI:', 'gatherpress-alpha' ); ?>
		<code id="cli-command" style="background: #fff; padding: 4px 8px; margin-left: 5px; cursor: pointer; border: 1px solid #ddd; border-radius: 3px;" title="<?php esc_attr_e( 'Click to copy', 'gatherpress-alpha' ); ?>">wp gatherpress alpha fix</code>
		<span id="copy-feedback" style="margin-left: 10px; color: #008a20; display: none; font-weight: bold;"><?php esc_html_e( 'Copied!', 'gatherpress-alpha' ); ?></span>
	</p>
</div>
<p>
	<?php
	if ( null !== $gatherpress_alpha_last_version ) {
		printf(
			/* translators: %s: version number. */
			esc_html__( 'Compatibility updates last ran at version %s. Versions marked Pending will be applied on the next run.', 'gatherpress-alpha' ),
			'<strong>' . esc_html( $gatherpress_alpha_last_version ) . '</strong>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		);
	} else {
		esc_html_e( 'Compatibility updates have not been run on this site yet. All versions below are pending and will be applied on the next run.', 'gatherpress-alpha' );
	}
	?>
</p>

<details class="gatherpress-alpha-version" open>
	<summary><?php esc_html_e( 'Version 0.38.0 Fixes', 'gatherpress-alpha' ); ?><?php $gatherpress_alpha_badge( $gatherpress_alpha_is_pending( '0.38.0' ) ); ?></summary>

	<p><strong><?php esc_html_e( 'Venue Map Renamed to Map:', 'gatherpress-alpha' ); ?></strong></p>
	<p><?php esc_html_e( 'GatherPress 0.38.0 renamed the Venue Map block to the Map block. Inside a Venue block it is the Venue Map, and placed directly in a Query Loop it is the new Event Map. The block\'s settings are unchanged. This migration will:', 'gatherpress-alpha' ); ?></p>
	<ul>
		<li><?php esc_html_e( 'Rename saved Venue Map blocks to the Map block in posts, events, venues, templates, template parts, patterns, and block widgets, including those inside RSVP block templates', 'gatherpress-alpha' ); ?></li>
	</ul>
	<p><em><?php esc_html_e( 'Until GatherPress 0.39.0 the old block name and its CSS class names keep working, so templates and theme CSS outside the database have time to be updated to gatherpress/map and the gatherpress-map class names. It is safe to run more than once.', 'gatherpress-alpha' ); ?></em></p>

	<p><strong><?php esc_html_e( 'Map Settings Renamed:', 'gatherpress-alpha' ); ?></strong></p>
	<p><?php esc_html_e( 'GatherPress 0.38.0 moved the map settings from the Venues tab to their own Maps tab, and dropped "venue" from the names of the Map block defaults. This migration will:', 'gatherpress-alpha' ); ?></p>
	<ul>
		<li><?php esc_html_e( 'Rename the saved Map block defaults (render mode, zoom, height, aspect ratio, scale, and map type) from venue_map_* to map_*, keeping a value already saved under the new name', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'On multisite, rename the network\'s copies of these settings, and the network\'s list of settings its sites inherit', 'gatherpress-alpha' ); ?></li>
	</ul>
	<p><em><?php esc_html_e( 'Until GatherPress 0.39.0 the old names are still read, so saved values keep working until this runs. It is safe to run more than once.', 'gatherpress-alpha' ); ?></em></p>

	<p><strong><?php esc_html_e( 'Deleted RSVPs Cleaned Up:', 'gatherpress-alpha' ); ?></strong></p>
	<p><?php esc_html_e( 'Before GatherPress 0.38.0, deleting an RSVP left its status and provider behind in the database. GatherPress 0.38.0 removes them with the RSVP. This migration will:', 'gatherpress-alpha' ); ?></p>
	<ul>
		<li><?php esc_html_e( 'Remove what RSVPs deleted in the past left behind, and correct the counts that still included them', 'gatherpress-alpha' ); ?></li>
	</ul>
	<p><em><?php esc_html_e( 'Existing RSVPs do not change, including those in the trash. It is safe to run more than once.', 'gatherpress-alpha' ); ?></em></p>

	<p><strong><?php esc_html_e( 'Names Restored on Members\' RSVPs:', 'gatherpress-alpha' ); ?></strong></p>
	<p><?php esc_html_e( 'From GatherPress 0.35.1 to 0.37.3, changing an anonymous RSVP could replace the member\'s name on it with "Anonymous", which administrators then saw too. A name that was the member\'s email address could be replaced with "Attendee". GatherPress 0.38.0 keeps the name. This migration will:', 'gatherpress-alpha' ); ?></p>
	<ul>
		<li><?php esc_html_e( 'Give each member\'s RSVP stored as "Anonymous" or "Attendee" the current display name of their account', 'gatherpress-alpha' ); ?></li>
	</ul>
	<p><em><?php esc_html_e( 'An RSVP that is still anonymous stays hidden from everyone who cannot moderate comments, and visitors see "Attendee" for a name that is an email address. An RSVP whose account was deleted cannot get its name back. It is safe to run more than once.', 'gatherpress-alpha' ); ?></em></p>

	<p><strong><?php esc_html_e( 'RSVPs From Other Systems Matched to the Right Person:', 'gatherpress-alpha' ); ?></strong></p>
	<p><?php esc_html_e( 'This only affects sites with a plugin that adds RSVPs from another system, such as ticketing, using that system\'s IDs. GatherPress 0.38.0 finds such an RSVP by the system and the ID together. This migration will:', 'gatherpress-alpha' ); ?></p>
	<ul>
		<li><?php esc_html_e( 'Store the system and the ID together on RSVPs saved before 0.38.0, so a person who changes their RSVP does not get a second one', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Move a person\'s older RSVP to the trash when they already have two for the same event, keeping the newest. If the site has the trash turned off, the older one is deleted for good', 'gatherpress-alpha' ); ?></li>
	</ul>
	<p><em><?php esc_html_e( 'It is safe to run more than once.', 'gatherpress-alpha' ); ?></em></p>
</details>

<details class="gatherpress-alpha-version">
	<summary><?php esc_html_e( 'Version 0.37.3 Fixes', 'gatherpress-alpha' ); ?><?php $gatherpress_alpha_badge( $gatherpress_alpha_is_pending( '0.37.3' ) ); ?></summary>

	<p><strong><?php esc_html_e( 'Duplicated Events Can Be Saved Again:', 'gatherpress-alpha' ); ?></strong></p>
	<p><?php esc_html_e( 'Before GatherPress 0.37.3, an event copied by a duplicate or import tool could get its RSVP setting stored twice, and the block editor then failed to save it with a database error. GatherPress 0.37.3 stores it once. This migration will:', 'gatherpress-alpha' ); ?></p>
	<ul>
		<li><?php esc_html_e( 'Keep one RSVP setting for each event that has two or more: the last one stored, which is the setting copied from the original event', 'gatherpress-alpha' ); ?></li>
	</ul>
	<p><em><?php esc_html_e( 'An event whose original had RSVP turned off will show RSVP turned off after this runs. It is safe to run more than once.', 'gatherpress-alpha' ); ?></em></p>
</details>

<details class="gatherpress-alpha-version">
	<summary><?php esc_html_e( 'Version 0.36.1 Fixes', 'gatherpress-alpha' ); ?><?php $gatherpress_alpha_badge( $gatherpress_alpha_is_pending( '0.36.1' ) ); ?></summary>

	<p><strong><?php esc_html_e( 'Password-Protected Venues:', 'gatherpress-alpha' ); ?></strong></p>
	<p><?php esc_html_e( 'GatherPress 0.36.1 keeps a password-protected venue\'s details, and its link to the events held there, private for viewers without its password, as the Venue block already did. The venue\'s name stays public, as for any password-protected post. Data saved before 0.36.1 still carries those details, so this migration will:', 'gatherpress-alpha' ); ?></p>
	<ul>
		<li><?php esc_html_e( 'Rename venue terms that were saved with a "Protected: " or "Private: " prefix to the venue\'s title, leaving a term somebody renamed by hand untouched', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Clear the address and coordinates copied from a password-protected venue onto its events, past events included, keeping them on the venue so its events get them back if the password is removed', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Mark a password-protected venue\'s own location as not public, keeping the location itself', 'gatherpress-alpha' ); ?></li>
	</ul>
	<p><em><?php esc_html_e( 'Upcoming events clear their copied location on their own the next time they are viewed. This migration also covers past events, which GatherPress no longer refreshes. It is safe to run more than once.', 'gatherpress-alpha' ); ?></em></p>

	<p><strong><?php esc_html_e( 'Password-Protected Events:', 'gatherpress-alpha' ); ?></strong></p>
	<p><?php esc_html_e( 'GatherPress 0.36.1 marks a password-protected event\'s location as not public, and keeps its date and place out of the REST API for viewers without its password. Events saved before 0.36.1 can still have their location marked public, so this migration will:', 'gatherpress-alpha' ); ?></p>
	<ul>
		<li><?php esc_html_e( 'Mark the location of password-protected events as not public, past events included, keeping the location itself', 'gatherpress-alpha' ); ?></li>
	</ul>
	<p><em><?php esc_html_e( 'GatherPress rechecks an event when it is saved, or when an upcoming one is viewed, so this covers past events that are not saved again. It is safe to run more than once.', 'gatherpress-alpha' ); ?></em></p>

	<p><strong><?php esc_html_e( 'Network RSVP Settings Normalized:', 'gatherpress-alpha' ); ?></strong></p>
	<p><?php esc_html_e( 'The 0.35.0 RSVP settings migration only updated each site\'s own settings, so on multisite the network\'s copies kept the old values. GatherPress 0.37.0 no longer reads those values, so a subsite inheriting them from the network turns RSVP on for every event, even where an organizer turned it off, and never schedules RSVP cleanup. This migration will:', 'gatherpress-alpha' ); ?></p>
	<ul>
		<li><?php esc_html_e( 'Rename the network\'s RSVP Mode value: all_on becomes enabled, per_event_on becomes per_event_enabled, and per_event_off becomes per_event_disabled (Disabled is unchanged)', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Rename the network\'s RSVP cleanup toggle value: off becomes disabled and on becomes enabled', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Leave absent or already-normalized values untouched, so it is safe to run more than once', 'gatherpress-alpha' ); ?></li>
	</ul>
	<p><em><?php esc_html_e( 'Single sites are not affected. Their values were already normalized by the 0.35.0 migration.', 'gatherpress-alpha' ); ?></em></p>
</details>

<details class="gatherpress-alpha-version">
	<summary><?php esc_html_e( 'Version 0.36.0 Breaking Changes', 'gatherpress-alpha' ); ?><?php $gatherpress_alpha_badge( $gatherpress_alpha_is_pending( '0.36.0' ) ); ?></summary>

	<p><strong><?php esc_html_e( 'Settings and Event Meta Renamed:', 'gatherpress-alpha' ); ?></strong></p>
	<p><?php esc_html_e( 'Several settings and two event meta keys were renamed so their names say what they mean. Maximum Attendance Limit is now Capacity, Maximum Number of Guests is now Guest Limit, and the six Venue Map defaults drop the redundant word "default". This migration will:', 'gatherpress-alpha' ); ?></p>
	<ul>
		<li><?php esc_html_e( 'Rename the thirteen renamed settings in place, keeping each value', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Rename the matching event meta: gatherpress_max_attendance_limit becomes gatherpress_capacity, and gatherpress_max_guest_limit becomes gatherpress_guest_limit', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Drop a stale row wherever the new name already holds a value, so no event is left with two', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'On multisite, rename the network\'s own copies of those settings and update the list of options subsites inherit, neither of which a per-site pass can reach', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Leave settings that were not renamed untouched, so it is safe to run more than once', 'gatherpress-alpha' ); ?></li>
	</ul>
	<p><em><?php esc_html_e( 'GatherPress 0.36.0 still answers to the former names, so nothing breaks before this runs. That fallback is removed in 0.37.0, so this migration needs to have run before updating to it.', 'gatherpress-alpha' ); ?></em></p>

	<p><strong><?php esc_html_e( 'Event Date Separator Reset:', 'gatherpress-alpha' ); ?></strong></p>
	<p><?php esc_html_e( 'The Event Date block used to save the English word "to" as its default separator, and GatherPress translated that value back when rendering. 0.36.0 stopped doing that, so a separator is now shown exactly as it was typed. This migration will:', 'gatherpress-alpha' ); ?></p>
	<ul>
		<li><?php esc_html_e( 'Remove the saved "to" separator from Event Date blocks in events, templates, and template parts, which puts them back on the translated default', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Leave a separator somebody chose, such as a different word or a dash, exactly as it is', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Leave every other Event Date setting untouched', 'gatherpress-alpha' ); ?></li>
	</ul>
	<p><em><?php esc_html_e( 'Blocks that keep the old value show the English "to" on a translated site until this runs.', 'gatherpress-alpha' ); ?></em></p>
</details>

<details class="gatherpress-alpha-version">
	<summary><?php esc_html_e( 'Version 0.35.0 Breaking Changes', 'gatherpress-alpha' ); ?><?php $gatherpress_alpha_badge( $gatherpress_alpha_is_pending( '0.35.0' ) ); ?></summary>

	<p><strong><?php esc_html_e( 'Icon Block Replaced:', 'gatherpress-alpha' ); ?></strong></p>
	<p><?php esc_html_e( 'The GatherPress Icon block has been replaced with the WordPress core Icon block introduced in WordPress 7.0. This migration will:', 'gatherpress-alpha' ); ?></p>
	<ul>
		<li><?php esc_html_e( 'Convert all GatherPress Icon blocks to core Icon blocks across every post type, including templates, template parts, reusable blocks, and block widgets', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Map each icon to its closest equivalent in the WordPress icon library', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Preserve icon size, color, alignment, anchor, custom classes, and margins', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Update icons saved inside RSVP block status templates', 'gatherpress-alpha' ); ?></li>
	</ul>
	<p><em><?php esc_html_e( 'Requires WordPress 7.0 or newer. Icon blocks that are not migrated will show a "missing block" notice in the editor once the GatherPress Icon block is removed.', 'gatherpress-alpha' ); ?></em></p>

	<p><strong><?php esc_html_e( 'Venue Map Sizing Changed:', 'gatherpress-alpha' ); ?></strong></p>
	<p><?php esc_html_e( 'The Venue Map block now always fills its container — use wide or full alignment for larger maps — and height is the only stored dimension, kept as a CSS value in the block\'s style attribute. This migration will:', 'gatherpress-alpha' ); ?></p>
	<ul>
		<li><?php esc_html_e( 'Convert saved numeric height values on Venue Map blocks to the new format across every post type, including templates, template parts, reusable blocks, and block widgets', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Remove saved width values — the map\'s width now comes from its container and alignment', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Drop stored "auto" (zero) values — an absent height means the aspect ratio shapes the map', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Leave aspect ratio, zoom, and all other map settings untouched', 'gatherpress-alpha' ); ?></li>
	</ul>
	<p><em><?php esc_html_e( 'Unmigrated blocks render at the default size until this migration runs.', 'gatherpress-alpha' ); ?></em></p>

	<p><strong><?php esc_html_e( 'Venue Inner Layout Changed:', 'gatherpress-alpha' ); ?></strong></p>
	<p><?php esc_html_e( 'The Venue block\'s inner layout now defaults to flow, so its contents follow the venue\'s own width in every alignment. This migration will:', 'gatherpress-alpha' ); ?></p>
	<ul>
		<li><?php esc_html_e( 'Remove stored constrained inner layouts from Venue blocks (saved when layout or justification controls were used under the old default) across every post type, templates, reusable blocks, and block widgets', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Leave alignment and all other Venue settings untouched', 'gatherpress-alpha' ); ?></li>
	</ul>
	<p><em><?php esc_html_e( 'Older versions never applied the venue\'s inner layout on the site frontend, so removing these keeps pages rendering exactly as they always have. Constrained content can be re-enabled per block with the layout panel\'s content-width toggle, which now works on the frontend as well.', 'gatherpress-alpha' ); ?></em></p>

	<p><strong><?php esc_html_e( 'RSVP Settings Vocabulary Normalized:', 'gatherpress-alpha' ); ?></strong></p>
	<p><?php esc_html_e( 'The RSVP settings page now stores its values in one enabled/disabled vocabulary, so the saved value matches the label shown in the dropdown. This migration will:', 'gatherpress-alpha' ); ?></p>
	<ul>
		<li><?php esc_html_e( 'Rename the RSVP Mode values: all_on becomes enabled, per_event_on becomes per_event_enabled, and per_event_off becomes per_event_disabled (Disabled is unchanged)', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Rename the RSVP cleanup toggle values: off becomes disabled and on becomes enabled', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Leave absent or already-normalized values untouched, so it is safe to run more than once', 'gatherpress-alpha' ); ?></li>
	</ul>
	<p><em><?php esc_html_e( 'Until this runs, a site on a per-event RSVP Mode has RSVP turned on for every event, even where an organizer turned it off, and RSVP cleanup is never scheduled. Afterward RSVP behaves exactly as it did before the update.', 'gatherpress-alpha' ); ?></em></p>
</details>

<details class="gatherpress-alpha-version">
	<summary><?php esc_html_e( 'Version 0.34.0 Breaking Changes', 'gatherpress-alpha' ); ?><?php $gatherpress_alpha_badge( $gatherpress_alpha_is_pending( '0.34.0' ) ); ?></summary>

	<p><strong><?php esc_html_e( 'Events List Block Replaced:', 'gatherpress-alpha' ); ?></strong></p>
	<p><?php esc_html_e( 'The deprecated Events List block has been replaced with the Event Query Loop, a variation of the core Query Loop block. This migration will:', 'gatherpress-alpha' ); ?></p>
	<ul>
		<li><?php esc_html_e( 'Convert all Events List blocks to Event Query Loop blocks', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Preserve event type (upcoming/past), number of events, date format, and display options', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Migrate topic and venue taxonomy filters', 'gatherpress-alpha' ); ?></li>
	</ul>

	<p><strong><?php esc_html_e( 'Venue Block Updated:', 'gatherpress-alpha' ); ?></strong></p>
	<p><?php esc_html_e( 'The Venue block now uses inner blocks for venue details. This migration will:', 'gatherpress-alpha' ); ?></p>
	<ul>
		<li><?php esc_html_e( 'Replace self-closing Venue blocks with the new inner block structure (address, phone, website, map)', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Automatically use the Online Event block for events with an online venue', 'gatherpress-alpha' ); ?></li>
	</ul>

	<p><strong><?php esc_html_e( 'Online Event Block Updated:', 'gatherpress-alpha' ); ?></strong></p>
	<ul>
		<li><?php esc_html_e( 'Replace self-closing Online Event blocks with the new inner block structure (icon and event link)', 'gatherpress-alpha' ); ?></li>
	</ul>

	<p><strong><?php esc_html_e( 'Settings Consolidated:', 'gatherpress-alpha' ); ?></strong></p>
	<p><?php esc_html_e( 'Plugin settings have been refactored into a single flat option for simplicity. This migration will:', 'gatherpress-alpha' ); ?></p>
	<ul>
		<li><?php esc_html_e( 'Merge gatherpress_general and gatherpress_leadership options into gatherpress_settings', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Flatten nested section/option structure into a single key-value store', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Rename URL keys: events → events_url, venues → venues_url, topics → topics_url', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Remove old options after successful migration', 'gatherpress-alpha' ); ?></li>
	</ul>

	<p><strong><?php esc_html_e( 'Venue Information Split Into Individual Meta Keys:', 'gatherpress-alpha' ); ?></strong></p>
	<p><?php esc_html_e( 'Venue address, phone, website, and coordinates are now stored as individual post meta keys instead of a single JSON blob, so they can be bound to blocks via core/post-meta block bindings. This migration will:', 'gatherpress-alpha' ); ?></p>
	<ul>
		<li><?php esc_html_e( 'Decode the gatherpress_venue_information JSON for each venue', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Write each non-empty field to its own meta key: gatherpress_address, gatherpress_latitude, gatherpress_longitude, gatherpress_phone, gatherpress_website', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Remove the original JSON blob once the individual fields are written', 'gatherpress-alpha' ); ?></li>
	</ul>
</details>

<details class="gatherpress-alpha-version">
	<summary><?php esc_html_e( 'Version 0.33.0 Breaking Changes', 'gatherpress-alpha' ); ?><?php $gatherpress_alpha_badge( $gatherpress_alpha_is_pending( '0.33.0' ) ); ?></summary>

	<p><strong><?php esc_html_e( 'Add to Calendar Block Updated:', 'gatherpress-alpha' ); ?></strong></p>
	<ul>
		<li><?php esc_html_e( 'Replace self-closing Add to Calendar blocks with the new inner block structure', 'gatherpress-alpha' ); ?></li>
	</ul>

	<p><strong><?php esc_html_e( 'RSVP Form Blocks Replaced:', 'gatherpress-alpha' ); ?></strong></p>
	<ul>
		<li><?php esc_html_e( 'Convert the deprecated RSVP Guest Count Input and RSVP Anonymous Checkbox blocks to the new Form Field block', 'gatherpress-alpha' ); ?></li>
	</ul>

	<p><strong><?php esc_html_e( 'CSS Class Names Updated:', 'gatherpress-alpha' ); ?></strong></p>
	<ul>
		<li><?php esc_html_e( 'Rename modal, form field, and RSVP state classes in saved block content to the new naming conventions (for example gatherpress--open-modal becomes gatherpress-modal--trigger-open)', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Update class names inside saved RSVP block status templates', 'gatherpress-alpha' ); ?></li>
	</ul>
</details>

<details class="gatherpress-alpha-version">
	<summary><?php esc_html_e( 'Version 0.32.0 Breaking Changes', 'gatherpress-alpha' ); ?><?php $gatherpress_alpha_badge( $gatherpress_alpha_is_pending( '0.32.0' ) ); ?></summary>

	<p><strong><?php esc_html_e( 'RSVP Blocks Updated:', 'gatherpress-alpha' ); ?></strong></p>
	<ul>
		<li><?php esc_html_e( 'Replace self-closing RSVP and RSVP Response blocks in event content with the new inner block structure', 'gatherpress-alpha' ); ?></li>
	</ul>
</details>

<details class="gatherpress-alpha-version">
	<summary><?php esc_html_e( 'Version 0.31.0 Breaking Changes', 'gatherpress-alpha' ); ?><?php $gatherpress_alpha_badge( $gatherpress_alpha_is_pending( '0.31.0' ) ); ?></summary>

	<p><strong><?php esc_html_e( 'Event Datetime Meta Consolidated:', 'gatherpress-alpha' ); ?></strong></p>
	<ul>
		<li><?php esc_html_e( 'Add the consolidated gatherpress_datetime meta to every event and resave stored datetimes', 'gatherpress-alpha' ); ?></li>
	</ul>
</details>

<details class="gatherpress-alpha-version">
	<summary><?php esc_html_e( 'Version 0.30.0 Breaking Changes', 'gatherpress-alpha' ); ?><?php $gatherpress_alpha_badge( $gatherpress_alpha_is_pending( '0.30.0' ) ); ?></summary>

	<p><strong><?php esc_html_e( 'RSVP Storage Moved to Comments:', 'gatherpress-alpha' ); ?></strong></p>
	<ul>
		<li><?php esc_html_e( 'Migrate all RSVPs from the custom gatherpress_rsvps table to the WordPress comments system, preserving original timestamps', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Drop the custom table after migration', 'gatherpress-alpha' ); ?></li>
	</ul>
</details>

<details class="gatherpress-alpha-version">
	<summary><?php esc_html_e( 'Version 0.29.0 Breaking Changes', 'gatherpress-alpha' ); ?><?php $gatherpress_alpha_badge( $gatherpress_alpha_is_pending( '0.29.0' ) ); ?></summary>

	<p><strong><?php esc_html_e( 'Plugin Prefix Renamed (gp_ to gatherpress_):', 'gatherpress-alpha' ); ?></strong></p>
	<ul>
		<li><?php esc_html_e( 'Rename the custom events and RSVPs tables, the event and venue post types, and the topic and venue taxonomies', 'gatherpress-alpha' ); ?></li>
		<li><?php esc_html_e( 'Rename post meta, user meta, and all plugin options to the gatherpress_ prefix', 'gatherpress-alpha' ); ?></li>
	</ul>
</details>

<p><em><?php esc_html_e( 'These migrations automatically update saved block content, settings, templates, and reusable blocks in your database.', 'gatherpress-alpha' ); ?></em></p>
<p id="gatherpress-saving" class="gatherpress-saving">
	<span class="spinner is-active"></span>
	<span class="gatherpress-message">
		<?php esc_html_e( 'This may take a minute. Please be patient and do not close this window.', 'gatherpress-alpha' ); ?>
	</span>
</p>
<p class="submit">
	<button id="gatherpress-alpha" class="button button-primary">
		<?php esc_html_e( 'Apply Updates', 'gatherpress-alpha' ); ?>
	</button>
</p>
<script>
	// Click to copy CLI command functionality
	document.getElementById('cli-command').addEventListener('click', function() {
		const command = this.innerText;

		// Check if clipboard API is available (requires HTTPS)
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(command).then(function() {
				document.getElementById('copy-feedback').style.display = 'inline';
				setTimeout(function() {
					document.getElementById('copy-feedback').style.display = 'none';
				}, 2000);
			}).catch(function(err) {
				// Fallback if clipboard API fails
				fallbackCopy(command);
			});
		} else {
			// Use fallback for older browsers or non-HTTPS
			fallbackCopy(command);
		}

		function fallbackCopy(text) {
			const textArea = document.createElement('textarea');
			textArea.value = text;
			textArea.style.position = 'fixed';
			textArea.style.left = '-999999px';
			document.body.appendChild(textArea);
			textArea.select();
			try {
				document.execCommand('copy');
				document.getElementById('copy-feedback').style.display = 'inline';
				setTimeout(function() {
					document.getElementById('copy-feedback').style.display = 'none';
				}, 2000);
			} catch (err) {
				console.error('Failed to copy text');
			}
			document.body.removeChild(textArea);
		}
	});

	const gatherPressAlphaButton = document.getElementById('gatherpress-alpha');

	// Hide the spinner and wait for a paint, so it is gone before the alert blocks the page.
	function gatherPressAlphaNotify(message) {
		document.getElementById('gatherpress-saving').classList.remove('gatherpress-is-saving');

		return new Promise(resolve => requestAnimationFrame(() => setTimeout(() => {
			alert(message);
			resolve();
		}, 0)));
	}

	document.getElementById('gatherpress-alpha').addEventListener('click', function(e) {
		e.preventDefault();
		gatherPressAlphaButton.disabled = true;
		document.getElementById('gatherpress-saving').classList.add('gatherpress-is-saving');

		// Define the data to be sent in the request
		const data = { action: 'gatherpress_alpha', nonce: '<?php echo wp_create_nonce( 'gatherpress_alpha_nonce' ); ?>' };

		// Create a configuration object for the fetch call
		const fetchConfig = {
			method: 'POST', // Set HTTP method to POST
			headers: {
				'Content-Type': 'application/x-www-form-urlencoded', // Set appropriate content type
			},
			body: new URLSearchParams(data) // Encode your data as URL-encoded string
		};

		// Perform the fetch call to the specified URL
		fetch(window.ajaxurl, fetchConfig)
		.then(response => {
			if (!response.ok) {
				throw new Error('<?php esc_html_e( 'Network response was not ok.', 'gatherpress-alpha' ); ?>'); // Throw an error if response is not ok.
			}

			return response.json(); // Parse JSON from the response.
		})
		.then(response => {
			if (!response.success) {
				throw new Error('<?php esc_html_e( 'Something went wrong!', 'gatherpress-alpha' ); ?>');
			}

			// Reload so the badges reflect the run.
			return gatherPressAlphaNotify('<?php esc_html_e( 'Success!', 'gatherpress-alpha' ); ?>')
				.then(() => window.location.reload());
		})
		.catch(error => {
			console.error(error);
			gatherPressAlphaButton.disabled = false;
			gatherPressAlphaNotify('<?php esc_html_e( 'Something went wrong!', 'gatherpress-alpha' ); ?>');
		});
	});
</script>
