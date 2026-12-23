<?php
/**
 * Manages plugin setup for GatherPress Alpha.
 *
 * @package GatherPress_Alpha
 */

namespace GatherPress_Alpha;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

use GatherPress\Core\Event;
use GatherPress\Core\Geo_Sync;
use GatherPress\Core\Rsvp;
use GatherPress\Core\Rsvp\Cache as Rsvp_Cache;
use GatherPress\Core\Rsvp\External_Id;
use GatherPress\Core\Rsvp\Occurrence_Link;
use GatherPress\Core\Rsvp_Query;
use GatherPress\Core\Traits\Singleton;
use GatherPress\Core\Settings;
use GatherPress\Core\Shadow_Source;
use GatherPress\Core\Utility;
use GatherPress_Alpha\Commands\Cli;
use WP_CLI;
use WP_Query;
use WP_Term;
use GatherPress\Core\Topic;
use GatherPress\Core\Venue;
use GatherPress\Core\Venue\Setup as Venue_Setup;

/**
 * Class Setup.
 *
 * Manages plugin setup and initialization.
 */
class Setup {
	/**
	 * Enforces a single instance of this class.
	 */
	use Singleton;

	/**
	 * Every version that ships a compatibility fix, oldest first.
	 *
	 * Each entry has a matching `fix__<version with underscores>()` method.
	 * Both `run_fixes()` and `is_fix_pending()` read this, so the banner and
	 * the Pending badges cover the same versions a run does.
	 *
	 * @var string[]
	 */
	const FIX_VERSIONS = array(
		'0.29.0',
		'0.30.0',
		'0.31.0',
		'0.32.0',
		'0.33.0',
		'0.34.0',
		'0.35.0',
		'0.36.0',
		'0.36.1',
		'0.37.3',
		'0.38.0',
	);

	/**
	 * The fix versions whose network-level settings pass has already run this request.
	 *
	 * @var array<string, bool>
	 */
	private array $migrated_network_settings = array();

	/**
	 * Whether the network-level RSVP settings values pass has already run this request.
	 *
	 * @var bool
	 */
	private bool $migrated_network_rsvp_setting_values = false;

	/**
	 * The names GatherPress shows in place of an attendee's own, once they are looked up.
	 *
	 * @var string[]
	 */
	private array $rsvp_placeholder_names = array();

	/**
	 * Constructor for the Setup class.
	 *
	 * Initializes and sets up various components of the plugin.
	 */
	protected function __construct() {
		$this->setup_cli();
		$this->setup_hooks();
	}

	/**
	 * Sets up WP-CLI commands for the GatherPress Alpha plugin.
	 *
	 * This method checks if WP-CLI is defined and active, and if so, adds the CLI commands
	 * specific to handling breaking changes in the GatherPress Alpha plugin.
	 *
	 * @return void
	 */
	protected function setup_cli(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'gatherpress alpha', Cli::class );
		}
	}

	/**
	 * Set up hooks for various purposes.
	 *
	 * This method adds hooks for different purposes as needed.
	 *
	 * @return void
	 */
	protected function setup_hooks(): void {
		add_action( 'gatherpress_sub_pages', array( $this, 'setup_sub_page' ) );
		add_action( 'gatherpress_settings_section', array( $this, 'settings_section' ), 9 );
		add_action( 'wp_ajax_gatherpress_alpha', array( $this, 'ajax_fix' ) );
		add_action(
			is_multisite() ? 'network_admin_notices' : 'admin_notices',
			array( $this, 'render_pending_fixes_notice' )
		);
	}

	/**
	 * Whether compatibility updates are still pending on this site.
	 *
	 * @return bool True when any version's fix is pending.
	 */
	public function has_pending_fixes(): bool {
		foreach ( self::FIX_VERSIONS as $fix_version ) {
			if ( $this->is_fix_pending( $fix_version ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the fix for a given version is still pending on this site.
	 *
	 * A run at exactly the running version counts as applied, so the notice
	 * and badges clear after a run on a pre-release and come back when the
	 * next one is installed. A run still repeats the fix for its own version
	 * on a pre-release (see `should_run_fix()`); this only decides what the
	 * screen shows.
	 *
	 * @param string $fix_version The version of the fix to check (e.g., "0.36.0").
	 * @return bool True when the fix is pending.
	 */
	public function is_fix_pending( string $fix_version ): bool {
		$last_version = $this->get_last_run_version();

		return GATHERPRESS_ALPHA_VERSION !== $last_version
			&& $this->should_run_fix( $fix_version, $last_version );
	}

	/**
	 * URL of the GatherPress Alpha settings screen.
	 *
	 * Alpha is a network-level concern on multisite, where it renders as a tab
	 * on the network settings page rather than as a per-site sub-page.
	 *
	 * @return string Admin URL for the Alpha screen.
	 */
	public function get_settings_url(): string {
		if ( is_multisite() ) {
			return add_query_arg(
				array(
					'page' => 'gatherpress-network-settings',
					'tab'  => 'alpha',
				),
				network_admin_url( 'settings.php' )
			);
		}

		return admin_url( 'edit.php?post_type=gatherpress_event&page=gatherpress_alpha' );
	}

	/**
	 * Whether the current request is already the Alpha screen.
	 *
	 * The notice points at that screen, so showing it there is just noise above
	 * the thing it is pointing to.
	 *
	 * @return bool True when the Alpha screen is being viewed.
	 */
	private function is_alpha_screen(): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only check on navigation parameters.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( is_multisite() ) {
			return 'gatherpress-network-settings' === $page && 'alpha' === $tab;
		}

		return 'gatherpress_alpha' === $page;
	}

	/**
	 * Render an admin notice while compatibility updates are pending.
	 *
	 * Alpha deliberately does not migrate on its own -- it rewrites saved post
	 * content, which should never happen unattended -- so the run is a decision
	 * an administrator makes. That only works if they know it is waiting, which
	 * previously meant finding a settings tab they had no reason to visit
	 * (GatherPress#2108).
	 *
	 * Not dismissible on purpose: it clears itself the moment the updates run,
	 * so it cannot nag past the point of being actionable.
	 *
	 * @return void
	 */
	public function render_pending_fixes_notice(): void {
		if ( ! $this->current_user_can_run_fixes() || $this->is_alpha_screen() || ! $this->has_pending_fixes() ) {
			return;
		}

		$message = sprintf(
			'<div style="display:flex;align-items:flex-start;gap:20px;">
				%1$s
				<div>
					<p style="margin:0 0 6px;font-size:1.08em;font-weight:600;color:#1769AA;">%2$s</p>
					<p style="margin:0 0 12px;">%3$s</p>
					<p style="margin:0;"><a href="%4$s" class="button button-primary">%5$s</a></p>
				</div>
			</div>',
			$this->get_logo(),
			esc_html__( 'GatherPress Alpha: compatibility updates are pending', 'gatherpress-alpha' ),
			esc_html__( 'Blocks and settings from an earlier version may not render correctly until you apply them.', 'gatherpress-alpha' ),
			esc_url( $this->get_settings_url() ),
			esc_html__( 'Review and apply updates', 'gatherpress-alpha' )
		);

		// wp_admin_notice() runs the message through wp_kses_post(), which allows
		// neither svg nor path. Permit them for the length of this one call
		// rather than hand-building the notice markup to get around it.
		add_filter( 'wp_kses_allowed_html', array( $this, 'allow_logo_markup' ), 10, 2 );

		wp_admin_notice(
			$message,
			array(
				'type'               => 'warning',
				'dismissible'        => false,
				'id'                 => 'gatherpress-alpha-pending-fixes',
				'additional_classes' => array( 'gatherpress-alpha-notice' ),
				'paragraph_wrap'     => false,
			)
		);

		remove_filter( 'wp_kses_allowed_html', array( $this, 'allow_logo_markup' ), 10 );
	}

	/**
	 * Permit the inline logo through wp_kses_post().
	 *
	 * Added immediately before the notice renders and removed immediately
	 * after, so the widened allowlist never applies to anything else. Scoped to
	 * the post context, which is the one wp_admin_notice() uses.
	 *
	 * @param array  $tags    Allowed HTML tags and their attributes.
	 * @param string $context The context the allowlist is being used in.
	 * @return array Allowed tags, with svg and path added in the post context.
	 */
	public function allow_logo_markup( array $tags, string $context ): array {
		if ( 'post' !== $context ) {
			return $tags;
		}

		$tags['svg']  = array(
			'xmlns'       => true,
			'viewbox'     => true,
			'width'       => true,
			'height'      => true,
			'aria-hidden' => true,
			'focusable'   => true,
			'style'       => true,
		);
		$tags['path'] = array(
			'fill' => true,
			'd'    => true,
		);

		return $tags;
	}

	/**
	 * The GatherPress mark, inlined as an SVG.
	 *
	 * Inlined rather than loaded from a file because the logo asset lives in
	 * core's `.wordpress-org/` directory, which `.distignore` keeps out of the
	 * distributed plugin, so there is nothing to link to at runtime.
	 *
	 * Decorative: the notice states who it is from in text, so the mark is
	 * hidden from assistive technology rather than repeating it.
	 *
	 * @return string Inline SVG markup.
	 */
	private function get_logo(): string {
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200" width="60" height="60" aria-hidden="true" focusable="false" style="flex-shrink:0;">'
			. '<path fill="#1769AA" d="M125.4,50.8V13.4c0-6.8-5.6-12.4-12.4-12.4H88.1c-6.8,0-12.4,5.6-12.4,12.4v37.3c0,6.8,5.6,12.4,12.4,12.4h24.9 C119.8,63.2,125.4,57.6,125.4,50.8z M100.5,13.4c6.8,0,12.4,5.6,12.4,12.4s-5.6,12.4-12.4,12.4s-12.4-5.6-12.4-12.4 S93.7,13.4,100.5,13.4z M200,175.1V75.6c0-13.7-11.2-24.9-24.9-24.9h-37.3v4.1c0,11.4-9.3,20.8-20.8,20.8H84 c-11.4,0-20.8-9.3-20.8-20.8v-4.1H25.9C12.2,50.8,1,61.9,1,75.6v99.5C1,188.8,12.2,200,25.9,200h149.2 C188.8,200,200,188.8,200,175.1z M187.6,100.5v74.6H13.4v-74.6H187.6z M88.1,125.4c0-6.8-2.7-12.4-6.2-12.4s-6.2,5.6-6.2,12.4 c0,6.8,2.7,12.4,6.2,12.4S88.1,132.2,88.1,125.4z M125.4,125.4c0-6.8-2.7-12.4-6.2-12.4s-6.2,5.6-6.2,12.4c0,6.8,2.7,12.4,6.2,12.4 S125.4,132.2,125.4,125.4z M51.2,140.4c11.4,6,29.1,9.8,49.3,9.8s37.8-3.9,49.3-9.8c-2.6,12.4-23.5,22.3-49.3,22.3 S53.9,152.9,51.2,140.4z"/>'
			. '</svg>';
	}

	/**
	 * Adds a sub-page for GatherPress Alpha to the existing sub-pages array.
	 *
	 * On a multisite install Alpha only applies at the network level (the
	 * breaking-change fixes are global to the install, not per-site), so the
	 * sub-page is hidden from individual site Settings and only appears at
	 * Network Admin → Settings → GatherPress. On single-site installs it
	 * continues to appear in the normal per-site Settings UI.
	 *
	 * @param array $sub_pages An associative array of existing sub-pages.
	 * @return array Modified array of sub-pages including the GatherPress Alpha sub-page.
	 */
	public function setup_sub_page( $sub_pages ): array {
		if ( is_multisite() && ! is_network_admin() ) {
			return $sub_pages;
		}

		$sub_pages['alpha'] = array(
			'name'     => __( 'Alpha', 'gatherpress-alpha' ),
			'priority' => 10,
			'sections' => array(
				'fix_gatherpress' => array(
					'name'        => __( 'Alpha', 'gatherpress-alpha' ),
					'description' => __( 'Fix breaking changes to GatherPress', 'gatherpress-alpha' ),
				),
			),
		);

		return $sub_pages;
	}

	/**
	 * Renders a custom settings section for GatherPress Alpha.
	 *
	 * Checks if the current settings page matches 'gatherpress_alpha'. If true,
	 * it removes the default settings section and renders a custom template.
	 *
	 * @param string $page The current settings page being rendered.
	 * @return void
	 */
	public function settings_section( string $page ): void {
		if ( 'gatherpress_alpha' === $page ) {
			remove_action( 'gatherpress_settings_section', array( Settings::get_instance(), 'render_settings_form' ) );
			Utility::render_template(
				sprintf( '%s/includes/templates/settings-section.php', GATHERPRESS_ALPHA_CORE_PATH ),
				array(),
				true
			);
		}
	}

	/**
	 * AJAX handler to fix issues specific to GatherPress Alpha.
	 *
	 * Verifies the nonce for security, performs the necessary fix operation,
	 * and sends a JSON response indicating success or failure.
	 *
	 * @return void
	 */
	public function ajax_fix(): void {
		if (
			! $this->current_user_can_run_fixes() ||
			! wp_verify_nonce( $_REQUEST['nonce'], 'gatherpress_alpha_nonce' )
		) {
			wp_send_json_error();
		}

		$this->fix();

		wp_send_json_success();
	}

	/**
	 * Extracts the base version from a version string with unstable suffix.
	 *
	 * For example: "0.33.0-alpha.1" becomes "0.33.0"
	 *              "0.33.0-beta.2" becomes "0.33.0"
	 *              "0.33.0-rc.1" becomes "0.33.0"
	 *
	 * @param string $version The version string to parse.
	 * @return string The base version without unstable suffix.
	 */
	private function get_base_version( string $version ): string {
		// If version contains a hyphen, extract the base version before it.
		if ( strpos( $version, '-' ) !== false ) {
			return substr( $version, 0, strpos( $version, '-' ) );
		}

		return $version;
	}

	/**
	 * Gets the last version of the plugin that ran fixes.
	 *
	 * @return string|null The last version that ran, or null if never run.
	 */
	private function get_last_run_version(): ?string {
		return get_option( 'gatherpress_alpha_last_version', null );
	}

	/**
	 * Sets the last version of the plugin that ran fixes.
	 *
	 * @param string $version The version to store.
	 * @return void
	 */
	private function set_last_run_version( string $version ): void {
		update_option( 'gatherpress_alpha_last_version', $version );
	}

	/**
	 * Checks if a fix version should be run based on the last run version.
	 *
	 * @param string      $fix_version  The version of the fix to check (e.g., "0.29.0").
	 * @param string|null $last_version The last version that ran, or null if never run.
	 * @return bool True if the fix should run, false otherwise.
	 */
	private function should_run_fix( string $fix_version, ?string $last_version ): bool {
		// If no version has been stored, run all fixes.
		if ( null === $last_version ) {
			return true;
		}

		// Extract base version from last run version (remove unstable suffix).
		$last_base_version = $this->get_base_version( $last_version );

		// Check if the last version was an unstable release (contains a hyphen).
		$is_unstable = strpos( $last_version, '-' ) !== false;

		// If it was an unstable release, run fixes >= base version (e.g., 0.33.0-alpha.1 should run 0.33.0).
		// If it was stable, only run fixes > base version.
		if ( $is_unstable ) {
			return version_compare( $fix_version, $last_base_version, '>=' );
		}

		return version_compare( $fix_version, $last_base_version, '>' );
	}

	/**
	 * Applies fixes specific to different versions of the plugin.
	 *
	 * This method calls version-specific fix methods to ensure compatibility
	 * and correct issues introduced in various plugin versions.
	 * It checks user capabilities to ensure the user has the appropriate permissions:
	 * - For multisite: the user must have the 'manage_network' capability.
	 * - For single site: the user must have the 'manage_options' capability.
	 * - If run via WP CLI, permission checks are bypassed.
	 *
	 * Only runs fixes for versions newer than the last recorded version.
	 *
	 * @return int Number of sites the fixes ran on.
	 */
	public function fix(): int {
		// Check if running via WP CLI.
		$is_cli = defined( 'WP_CLI' ) && WP_CLI;

		if ( ! $is_cli && ! $this->current_user_can_run_fixes() ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'gatherpress-alpha' ) );
		}

		if ( is_multisite() ) {
			// `number => 0` is required so WP doesn't silently cap the loop at 100 sites.
			$site_ids = get_sites(
				array(
					'fields'     => 'ids',
					'number'     => 0,
					'network_id' => get_current_site()->id,
				)
			);

			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );

				$this->run_fixes();

				restore_current_blog();
			}

			return count( $site_ids );
		}

		$this->run_fixes();

		return 1;
	}

	/**
	 * Whether the current user can run the compatibility fixes.
	 *
	 * Alpha is a network-level concern on multisite, so it takes a network
	 * administrator there and a site administrator otherwise.
	 *
	 * @return bool True when the user can run the fixes.
	 */
	private function current_user_can_run_fixes(): bool {
		return current_user_can( is_multisite() ? 'manage_network' : 'manage_options' );
	}

	/**
	 * Runs version-specific fixes based on the last recorded version.
	 *
	 * @return void
	 */
	private function run_fixes(): void {
		$last_version = $this->get_last_run_version();

		foreach ( self::FIX_VERSIONS as $fix_version ) {
			if ( ! $this->should_run_fix( $fix_version, $last_version ) ) {
				continue;
			}

			// '0.36.0' resolves to fix__0_36_0(), the naming every fix uses.
			$method = sprintf( 'fix__%s', str_replace( '.', '_', $fix_version ) );

			$this->$method();
		}

		// Update the stored version to current plugin version.
		$this->set_last_run_version( GATHERPRESS_ALPHA_VERSION );
	}

	/**
	 * Normalizes the network-level copies of the RSVP settings values.
	 *
	 * The 0.35.0 pass only rewrote each site's own option, so a network that
	 * kept RSVP Mode or the cleanup toggle in its settings still holds the
	 * pre-0.35.0 values in site meta, where `switch_to_blog()` does not reach.
	 * The 0.36.0 network pass then renamed `rsvp_cleanup_switch` without
	 * touching its value, which runs first, so each map is applied under the
	 * setting's current name.
	 *
	 * Runs once per request rather than once per site, and is idempotent
	 * either way.
	 *
	 * @return void
	 */
	private function migrate_network_rsvp_setting_values(): void {
		if ( ! is_multisite() || $this->migrated_network_rsvp_setting_values ) {
			return;
		}

		$this->migrated_network_rsvp_setting_values = true;

		$values = get_site_option( Settings::OPTION_NAME, array() );

		if ( ! is_array( $values ) ) {
			return;
		}

		$renamed = $this->get_renamed_settings( '0.36.0' );
		$changed = false;

		foreach ( $this->get_rsvp_setting_value_maps() as $key => $map ) {
			$name = $renamed[ $key ] ?? $key;

			if ( isset( $values[ $name ] ) && isset( $map[ $values[ $name ] ] ) ) {
				$values[ $name ] = $map[ $values[ $name ] ];
				$changed         = true;
			}
		}

		if ( $changed ) {
			update_site_option( Settings::OPTION_NAME, $values );
		}
	}

	/**
	 * Fixes specific data issues that changed in 0.38.0 of the plugin.
	 *
	 * @return void
	 */
	private function fix__0_38_0(): void {
		$this->rename_venue_map_blocks();
		$this->rename_venue_map_blocks_in_widgets();
		$this->migrate_renamed_settings( '0.38.0' );
		$this->migrate_renamed_network_settings( '0.38.0' );
		$this->remove_deleted_rsvp_terms();
		$this->restore_member_rsvp_names();
		$this->link_external_rsvps();
		$this->remove_duplicate_external_rsvps();
	}

	/**
	 * Adds RSVPs with an external ID to the table GatherPress 0.38.0 finds them by.
	 *
	 * Before 0.38.0 the ID was saved in comment meta only. Without a row in the
	 * table, the same person's next RSVP would be added beside the first
	 * instead of changing it.
	 *
	 * Only RSVPs without a row get one, so running this again changes nothing.
	 * One without a provider can't have a row.
	 *
	 * An RSVP that also has an account or an email address is left out. Saving
	 * an RSVP with an external ID could overwrite someone else's before 0.38.0,
	 * and those show that it did. It stays theirs.
	 *
	 * @return void
	 */
	private function link_external_rsvps(): void {
		global $wpdb;

		$external = External_Id::get_instance();

		// On a network, this can reach a site before a visit to it has created the table.
		if ( ! $external->is_ready() ) {
			$external->create_table();
		}

		$rsvps = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT comments.comment_ID, terms.slug, meta.meta_value
				FROM {$wpdb->commentmeta} meta
				INNER JOIN {$wpdb->comments} comments
					ON comments.comment_ID = meta.comment_id
				INNER JOIN {$wpdb->term_relationships} relationships
					ON relationships.object_id = comments.comment_ID
				INNER JOIN {$wpdb->term_taxonomy} taxonomies
					ON taxonomies.term_taxonomy_id = relationships.term_taxonomy_id
				INNER JOIN {$wpdb->terms} terms
					ON terms.term_id = taxonomies.term_id
				LEFT JOIN %i links
					ON links.comment_id = comments.comment_ID
				WHERE meta.meta_key = %s
				AND comments.comment_type = %s
				AND comments.user_id = 0
				AND comments.comment_author_email = ''
				AND taxonomies.taxonomy = %s
				AND links.comment_id IS NULL",
				External_Id::table(),
				'gatherpress_rsvp_external_id',
				Rsvp::COMMENT_TYPE,
				'_gatherpress_rsvp_provider'
			)
		);

		foreach ( $rsvps as $rsvp ) {
			$external_id = filter_var( $rsvp->meta_value, FILTER_VALIDATE_INT );

			// GatherPress only accepts whole numbers, so it can't read anything else.
			if ( false !== $external_id ) {
				$external->link( (int) $rsvp->comment_ID, $rsvp->slug, $external_id );
			}
		}
	}

	/**
	 * Removes a person's older RSVP when they have two for the same event.
	 *
	 * On GatherPress 0.38.0, someone whose RSVP wasn't in the table yet got a
	 * second one when they changed it. Both count, and withdrawing the newer one
	 * would bring the older one back. The newest is kept, as it is the one
	 * GatherPress finds. Runs after the table is filled, since that tells who an
	 * RSVP is for.
	 *
	 * Only approved RSVPs with the same provider, ID, event and occurrence are
	 * duplicates. The older one is deleted the way withdrawing deletes it, so it
	 * goes to the trash unless the site has the trash turned off.
	 *
	 * @return void
	 */
	private function remove_duplicate_external_rsvps(): void {
		global $wpdb;

		$occurrences = Occurrence_Link::get_instance();

		// Without this table, RSVPs to different occurrences would look like duplicates.
		if ( ! $occurrences->is_ready() ) {
			return;
		}

		// Newest first, and only people with more than one RSVP to an event.
		$rsvps = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT comments.comment_ID, comments.comment_post_ID, links.provider, links.external_id
				FROM %i links
				INNER JOIN {$wpdb->comments} comments
					ON comments.comment_ID = links.comment_id
				INNER JOIN (
					SELECT rsvps.comment_post_ID, people.provider, people.external_id
					FROM %i people
					INNER JOIN {$wpdb->comments} rsvps
						ON rsvps.comment_ID = people.comment_id
					WHERE rsvps.comment_type = %s
					AND rsvps.comment_approved = '1'
					GROUP BY rsvps.comment_post_ID, people.provider, people.external_id
					HAVING COUNT(*) > 1
				) repeated
					ON repeated.comment_post_ID = comments.comment_post_ID
					AND repeated.provider = links.provider
					AND repeated.external_id = links.external_id
				WHERE comments.comment_type = %s
				AND comments.comment_approved = '1'
				ORDER BY comments.comment_date_gmt DESC, comments.comment_ID DESC",
				External_Id::table(),
				External_Id::table(),
				Rsvp::COMMENT_TYPE,
				Rsvp::COMMENT_TYPE
			)
		);

		$people = array();

		foreach ( $rsvps as $rsvp ) {
			$people[ $rsvp->comment_post_ID . ' ' . $rsvp->external_id . ' ' . $rsvp->provider ][] = $rsvp;
		}

		foreach ( $people as $person ) {
			$post_id = (int) $person[0]->comment_post_ID;
			$kept    = array();

			foreach ( $person as $rsvp ) {
				// A person can have an RSVP for each occurrence of a repeating event. Not occurrence_of(),
				// which knows of no occurrences while the site has RSVPs turned off.
				$occurrence = $occurrences->linked_occurrence( (int) $rsvp->comment_ID, $post_id );

				if ( isset( $kept[ $occurrence ] ) ) {
					wp_delete_comment( (int) $rsvp->comment_ID );
				}

				$kept[ $occurrence ] = true;
			}

			Rsvp_Cache::delete( $post_id );
		}
	}

	/**
	 * Gives members' RSVPs stored under a placeholder the name of their account again.
	 *
	 * From 0.35.1 to 0.37.3, changing an anonymous RSVP saved "Anonymous", the
	 * name it is hidden behind, over the member's own. From 0.35.2, a name that
	 * was the member's email address was replaced with "Attendee" the same way.
	 * A member's RSVP takes its name from the account, so nobody typed those
	 * values in. The RSVP's anonymous setting is not touched, so GatherPress
	 * goes on hiding the name of one that is still anonymous.
	 *
	 * An RSVP whose account was deleted keeps the name it has. So does one made
	 * by email, without an account, which the query leaves out.
	 *
	 * @return void
	 */
	private function restore_member_rsvp_names(): void {
		global $wpdb;

		$names = $this->get_rsvp_placeholder_names();
		$rsvps = $wpdb->get_results(
			$wpdb->prepare(
				sprintf(
					"SELECT comments.comment_ID, comments.comment_post_ID, comments.comment_author, users.display_name
					FROM {$wpdb->comments} comments
					INNER JOIN {$wpdb->users} users
						ON users.ID = comments.user_id
					WHERE comments.comment_type = %%s
					AND comments.comment_author IN ( %s )",
					implode( ', ', array_fill( 0, count( $names ), '%s' ) )
				),
				array_merge( array( Rsvp::COMMENT_TYPE ), $names )
			)
		);

		foreach ( $rsvps as $rsvp ) {
			if ( '' === $rsvp->display_name || $rsvp->display_name === $rsvp->comment_author ) {
				continue;
			}

			$data = array( 'comment_author' => $rsvp->display_name );

			// GatherPress hides a name from visitors when it is also the RSVP's address, which "Anonymous"
			// was saved without. The name can be an address the account no longer has, so any address counts.
			if ( is_email( $rsvp->display_name ) ) {
				$data['comment_author_email'] = $rsvp->display_name;
			}

			// Not wp_update_comment(), which would run the hooks for an edited comment.
			$wpdb->update( $wpdb->comments, $data, array( 'comment_ID' => $rsvp->comment_ID ), '%s', '%d' );

			clean_comment_cache( (int) $rsvp->comment_ID );
			Rsvp_Cache::delete( (int) $rsvp->comment_post_ID );
		}
	}

	/**
	 * Gets the names GatherPress shows in place of an attendee's own, in every installed language.
	 *
	 * The name was saved in the language of the request that saved it, which
	 * can be the site's, the member's, or one the site used before. Built once
	 * per request, since it is the same for every site of a network.
	 *
	 * @return string[] The names, without duplicates.
	 */
	private function get_rsvp_placeholder_names(): array {
		if ( ! empty( $this->rsvp_placeholder_names ) ) {
			return $this->rsvp_placeholder_names;
		}

		$names = array( 'Anonymous', 'Attendee' );

		// The current language too, which can be in use without being installed.
		foreach ( array_merge( array( determine_locale() ), get_available_languages() ) as $locale ) {
			$switched = switch_to_locale( $locale );

			// phpcs:disable WordPress.WP.I18n.TextDomainMismatch -- GatherPress's own strings, as it saved them.
			$names[] = __( 'Anonymous', 'gatherpress' );
			$names[] = __( 'Attendee', 'gatherpress' );
			// phpcs:enable WordPress.WP.I18n.TextDomainMismatch

			if ( $switched ) {
				restore_previous_locale();
			}
		}

		$this->rsvp_placeholder_names = array_values( array_unique( $names ) );

		return $this->rsvp_placeholder_names;
	}

	/**
	 * Removes the term rows that deleted RSVPs left behind.
	 *
	 * WordPress deletes a comment's meta with the comment, but not its terms.
	 * Before 0.38.0, a deleted RSVP left its status and provider rows in
	 * wp_term_relationships, and the term counts still included it. Flags are
	 * covered too, for RSVPs deleted while GatherPress was not active.
	 *
	 * Only rows with no comment at all are removed: a trashed RSVP keeps its
	 * terms, since it can be restored. The counts are updated even when no row
	 * is removed, so a run that stopped in between is completed by the next.
	 *
	 * @return void
	 */
	private function remove_deleted_rsvp_terms(): void {
		global $wpdb;

		$taxonomies = array(
			'_gatherpress_rsvp_status',
			'_gatherpress_rsvp_provider',
			'_gatherpress_rsvp_flag',
		);

		foreach ( $taxonomies as $taxonomy ) {
			// No AS before the aliases: with it, the SQLite integration that
			// WordPress Playground uses fails to run a multi-table DELETE.
			$wpdb->query(
				$wpdb->prepare(
					"DELETE relationships FROM {$wpdb->term_relationships} relationships
					INNER JOIN {$wpdb->term_taxonomy} taxonomies
						ON taxonomies.term_taxonomy_id = relationships.term_taxonomy_id
					LEFT JOIN {$wpdb->comments} comments
						ON comments.comment_ID = relationships.object_id
					WHERE taxonomies.taxonomy = %s
					AND comments.comment_ID IS NULL",
					$taxonomy
				)
			);

			$term_taxonomy_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s",
					$taxonomy
				)
			);

			if ( ! empty( $term_taxonomy_ids ) && taxonomy_exists( $taxonomy ) ) {
				wp_update_term_count_now( array_map( 'intval', $term_taxonomy_ids ), $taxonomy );
			}
		}
	}

	/**
	 * Renames saved Venue Map blocks to the Map block.
	 *
	 * GatherPress 0.38.0 renamed `gatherpress/venue-map` to `gatherpress/map`,
	 * which is the Venue Map inside a Venue block and the Event Map directly in
	 * a Query Loop. The attributes are unchanged. Runs across all of wp_posts
	 * with no post type restriction: maps live in venue and event posts,
	 * templates, template parts, patterns, and reusable blocks. Inside an RSVP
	 * block's serializedInnerBlocks attribute the block name is stored escaped,
	 * so any post carrying serializedInnerBlocks is also a candidate.
	 *
	 * @return void
	 */
	private function rename_venue_map_blocks(): void {
		global $wpdb;

		$posts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content FROM {$wpdb->posts}
				WHERE post_content LIKE %s
				OR ( post_content LIKE %s AND post_content LIKE %s )",
				'%' . $wpdb->esc_like( 'gatherpress/venue-map' ) . '%',
				'%serializedInnerBlocks%',
				'%gatherpress%'
			)
		);

		foreach ( $posts as $post ) {
			$updated        = false;
			$blocks         = parse_blocks( $post->post_content );
			$updated_blocks = $this->rename_venue_map_blocks_recursive( $blocks, $updated );

			if ( $updated ) {
				$wpdb->update(
					$wpdb->posts,
					array( 'post_content' => serialize_blocks( $updated_blocks ) ),
					array( 'ID' => $post->ID ),
					array( '%s' ),
					array( '%d' )
				);
			}
		}
	}

	/**
	 * Renames Venue Map blocks in block widgets to the Map block.
	 *
	 * Block widgets are stored in the `widget_block` option rather than
	 * wp_posts, so they need their own pass.
	 *
	 * @return void
	 */
	private function rename_venue_map_blocks_in_widgets(): void {
		$widget_blocks = get_option( 'widget_block', array() );

		if ( ! is_array( $widget_blocks ) ) {
			return;
		}

		$option_updated = false;

		foreach ( $widget_blocks as $key => $widget ) {
			if (
				! is_array( $widget )
				|| empty( $widget['content'] )
				|| false === strpos( (string) $widget['content'], 'gatherpress' )
			) {
				continue;
			}

			$updated        = false;
			$blocks         = parse_blocks( $widget['content'] );
			$updated_blocks = $this->rename_venue_map_blocks_recursive( $blocks, $updated );

			if ( $updated ) {
				$widget_blocks[ $key ]['content'] = serialize_blocks( $updated_blocks );
				$option_updated                   = true;
			}
		}

		if ( $option_updated ) {
			update_option( 'widget_block', $widget_blocks );
		}
	}

	/**
	 * Recursively renames Venue Map blocks in a parsed block tree, including
	 * inside RSVP blocks' serializedInnerBlocks attribute.
	 *
	 * @param array $blocks  Array of block data.
	 * @param bool  $updated Reference to track if any updates were made.
	 * @return array Updated blocks array.
	 */
	private function rename_venue_map_blocks_recursive( array $blocks, bool &$updated ): array {
		foreach ( $blocks as &$block ) {
			if ( 'gatherpress/venue-map' === $block['blockName'] ) {
				$block['blockName'] = 'gatherpress/map';
				$updated            = true;
			}

			// RSVP blocks store per-status inner block templates as a JSON map
			// of status => serialized block markup.
			if ( 'gatherpress/rsvp' === $block['blockName'] && ! empty( $block['attrs']['serializedInnerBlocks'] ) ) {
				$inner_blocks_data = json_decode( $block['attrs']['serializedInnerBlocks'], true );

				if ( is_array( $inner_blocks_data ) ) {
					$data_updated = false;

					foreach ( $inner_blocks_data as $status => $serialized_blocks ) {
						$status_updated = false;
						$status_blocks  = $this->rename_venue_map_blocks_recursive( parse_blocks( $serialized_blocks ), $status_updated );

						if ( $status_updated ) {
							$inner_blocks_data[ $status ] = serialize_blocks( $status_blocks );
							$data_updated                 = true;
						}
					}

					if ( $data_updated ) {
						$block['attrs']['serializedInnerBlocks'] = wp_json_encode( $inner_blocks_data );
						$updated                                 = true;
					}
				}
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = $this->rename_venue_map_blocks_recursive( $block['innerBlocks'], $updated );
			}
		}

		return $blocks;
	}

	/**
	 * Fixes specific data issues that changed in 0.37.3 of the plugin.
	 *
	 * @return void
	 */
	private function fix__0_37_3(): void {
		$this->remove_duplicate_rsvp_meta();
	}

	/**
	 * Keeps one `gatherpress_enable_rsvp` row per post, the last one added.
	 *
	 * Before 0.37.3, GatherPress added this row while a post was being inserted.
	 * A tool that duplicates or imports a post copies its meta afterwards with
	 * `add_post_meta()`, which added a second row, and the block editor then
	 * failed to save the post. The last row holds the copied value.
	 *
	 * @return void
	 */
	private function remove_duplicate_rsvp_meta(): void {
		global $wpdb;

		$post_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT post_id FROM %i WHERE meta_key = %s GROUP BY post_id HAVING COUNT(*) > 1',
				$wpdb->postmeta,
				'gatherpress_enable_rsvp'
			)
		);

		if ( empty( $post_ids ) ) {
			return;
		}

		// No AS before the aliases: SQLite sites can't run the DELETE with it.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE earlier FROM {$wpdb->postmeta} earlier
				INNER JOIN {$wpdb->postmeta} later
					ON later.post_id = earlier.post_id
					AND later.meta_key = earlier.meta_key
					AND later.meta_id > earlier.meta_id
				WHERE earlier.meta_key = %s",
				'gatherpress_enable_rsvp'
			)
		);

		foreach ( $post_ids as $post_id ) {
			wp_cache_delete( (int) $post_id, 'post_meta' );
		}
	}

	/**
	 * Fixes specific data issues that changed in 0.36.1 of the plugin.
	 *
	 * @return void
	 */
	private function fix__0_36_1(): void {
		$this->rename_prefixed_shadow_terms();
		$this->clear_protected_venue_locations();
		$this->mark_protected_event_locations_not_public();
		$this->migrate_network_rsvp_setting_values();
	}

	/**
	 * Renames shadow terms named with a "Protected: " or "Private: " prefix.
	 *
	 * Before 0.36.1, a venue (or other shadow source) saved outside the admin,
	 * such as from the block editor, named its term with get_the_title(),
	 * which prefixes a password-protected or private post's title. 0.36.1
	 * names the term from the title alone. Every published or private post
	 * is checked, since a password removed before the upgrade leaves the
	 * prefix behind. A term is only renamed when its name is exactly the
	 * title in one of those prefixed formats, so one renamed by hand is left
	 * alone.
	 *
	 * @return void
	 */
	private function rename_prefixed_shadow_terms(): void {
		$shadow_source = Shadow_Source::get_instance();

		foreach ( get_post_types_by_support( Shadow_Source::SUPPORT ) as $post_type ) {
			$taxonomy = $shadow_source->get_taxonomy( $post_type );
			$posts    = get_posts(
				array(
					'post_type'   => $post_type,
					'post_status' => array( 'publish', 'private' ),
					'numberposts' => -1,
				)
			);

			foreach ( $posts as $post ) {
				// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filters, as get_the_title() applies them.
				/* translators: %s: Protected post title. */
				$protected_format = (string) apply_filters( 'protected_title_format', __( 'Protected: %s', 'default' ), $post );
				/* translators: %s: Private post title. */
				$private_format = (string) apply_filters( 'private_title_format', __( 'Private: %s', 'default' ), $post );
				// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

				$name      = $this->format_shadow_term_name( $post->post_title, $post->ID );
				$old_names = array(
					$this->format_shadow_term_name( sprintf( $protected_format, $post->post_title ), $post->ID ),
					$this->format_shadow_term_name( sprintf( $private_format, $post->post_title ), $post->ID ),
				);
				$term      = get_term_by( 'slug', $shadow_source->term_slug_from_post_name( $post->post_name ), $taxonomy );

				if ( $term instanceof WP_Term && $term->name !== $name && in_array( $term->name, $old_names, true ) ) {
					wp_update_term( $term->term_id, $taxonomy, array( 'name' => $name ) );
				}
			}
		}
	}

	/**
	 * Formats a title the way GatherPress names a shadow term from it.
	 *
	 * @param string $title   The title.
	 * @param int    $post_id The source post ID.
	 *
	 * @return string The term name.
	 */
	private function format_shadow_term_name( string $title, int $post_id ): string {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's filter, as GatherPress applies it.
		return html_entity_decode( (string) apply_filters( 'the_title', $title, $post_id ) );
	}

	/**
	 * Clears the location events copied from a password-protected venue.
	 *
	 * Before 0.36.1, the event location fields (`geo_*`) took a protected
	 * venue's address and coordinates, and they go out in the REST API.
	 * 0.36.1 no longer copies them. This clears the copies already saved and
	 * marks them not public, as 0.36.1 does, past events included, which
	 * GatherPress no longer refreshes. The cleared copies are kept on the
	 * venue, as 0.36.1 keeps them, so its events get them back if the
	 * password is removed. It also marks the venue's own copy not public.
	 *
	 * @return void
	 */
	private function clear_protected_venue_locations(): void {
		$venue_setup = Venue_Setup::get_instance();

		foreach ( array_unique( $venue_setup->get_venue_post_type_map() ) as $venue_post_type ) {
			$taxonomy = $venue_setup->get_taxonomy( $venue_post_type );
			$venues   = get_posts(
				array(
					'post_type'    => $venue_post_type,
					'post_status'  => 'any',
					'has_password' => true,
					'numberposts'  => -1,
				)
			);

			foreach ( $venues as $venue ) {
				Geo_Sync::write( $venue->ID, Geo_Sync::build_values( ( new Venue( $venue->ID ) )->get_information(), false ) );

				$term = get_term_by( 'slug', $venue_setup->term_slug_from_post_name( $venue->post_name ), $taxonomy );

				if ( ! $term instanceof WP_Term ) {
					continue;
				}

				$event_ids = get_objects_in_term( $term->term_id, $taxonomy );

				$this->clear_event_locations( $venue->ID, is_array( $event_ids ) ? array_map( 'intval', $event_ids ) : array() );
			}
		}
	}

	/**
	 * Clears the location a venue's events copied, keeping each copy on the venue.
	 *
	 * GatherPress 0.36.1 gives the kept copies back once the venue is public
	 * again, each event its own, so a past event keeps where it happened.
	 * Only the first copy is kept, and an event without a location has none
	 * to keep, so running this again changes nothing.
	 *
	 * @param int   $venue_id  The venue's post ID.
	 * @param int[] $event_ids The post IDs of the venue's events.
	 *
	 * @return void
	 */
	private function clear_event_locations( int $venue_id, array $event_ids ): void {
		// GatherPress 0.36.1's Geo_Sync::CLEARED_COPIES_META_KEY, spelled out so
		// this does not depend on the constant.
		$meta_key = '_gatherpress_geo_cleared_copies';
		$cleared  = get_post_meta( $venue_id, $meta_key, true );
		$cleared  = is_array( $cleared ) ? $cleared : array();

		update_meta_cache( 'post', $event_ids );

		foreach ( $event_ids as $event_id ) {
			$location = array(
				'latitude'  => (string) get_post_meta( $event_id, 'geo_latitude', true ),
				'longitude' => (string) get_post_meta( $event_id, 'geo_longitude', true ),
				'address'   => (string) get_post_meta( $event_id, 'geo_address', true ),
			);

			if ( ! isset( $cleared[ $event_id ] ) && '' !== implode( '', $location ) ) {
				$cleared[ $event_id ] = $location;
			}

			Geo_Sync::write( $event_id, Geo_Sync::build_values( array(), false ) );
		}

		if ( array() !== $cleared ) {
			update_post_meta( $venue_id, $meta_key, $cleared );
		}
	}

	/**
	 * Marks the location of password-protected events as not public.
	 *
	 * Before 0.36.1, an event's `geo_public` ignored its password. 0.36.1
	 * rechecks it when an event is saved, or when an upcoming one is viewed,
	 * so a past event keeps the old value until it is saved again. The
	 * location itself is kept, as 0.36.1 keeps it.
	 *
	 * @return void
	 */
	private function mark_protected_event_locations_not_public(): void {
		$event_ids = get_posts(
			array(
				'post_type'    => get_post_types_by_support( Venue::ASSIGNMENT_SUPPORT ),
				'post_status'  => 'any',
				'has_password' => true,
				'numberposts'  => -1,
				'fields'       => 'ids',
			)
		);

		update_meta_cache( 'post', $event_ids );

		foreach ( $event_ids as $event_id ) {
			if ( 1 === (int) get_post_meta( $event_id, 'geo_public', true ) ) {
				Geo_Sync::write( $event_id, array( 'geo_public' => 0 ) );
			}
		}
	}

	/**
	 * Fixes specific data issues that changed in 0.36.0 of the plugin.
	 *
	 * @return void
	 */
	private function fix__0_36_0(): void {
		$this->migrate_renamed_settings( '0.36.0' );
		$this->migrate_renamed_post_meta();
		$this->migrate_renamed_network_settings( '0.36.0' );
		$this->migrate_event_date_separator();
	}

	/**
	 * Settings renamed in a version, mapped former name to current name.
	 *
	 * 0.38.0 moved the map settings to their own Maps tab and dropped "venue"
	 * from the block default names.
	 *
	 * @param string $version The fix version, "0.36.0" or "0.38.0".
	 *
	 * @return array<string, string> Former name => current name.
	 */
	private function get_renamed_settings( string $version ): array {
		if ( '0.38.0' === $version ) {
			return array(
				'venue_map_type'         => 'map_type',
				'venue_map_render_mode'  => 'map_render_mode',
				'venue_map_zoom'         => 'map_zoom',
				'venue_map_height'       => 'map_height',
				'venue_map_aspect_ratio' => 'map_aspect_ratio',
				'venue_map_scale'        => 'map_scale',
			);
		}

		return array(
			'max_attendance_limit'           => 'capacity',
			'max_guest_limit'                => 'guest_limit',
			'rsvp_cleanup_switch'            => 'enable_rsvp_cleanup',
			'rsvp_cleanup_interval'          => 'rsvp_cleanup_multiplier',
			'post_or_event_date'             => 'use_event_date_for_publish',
			'map_tile_url_custom'            => 'custom_map_tile_url',
			'map_tile_attribution_custom'    => 'custom_map_tile_attribution',
			'venue_map_default_type'         => 'venue_map_type',
			'venue_map_default_render_mode'  => 'venue_map_render_mode',
			'venue_map_default_zoom'         => 'venue_map_zoom',
			'venue_map_default_height'       => 'venue_map_height',
			'venue_map_default_aspect_ratio' => 'venue_map_aspect_ratio',
			'venue_map_default_scale'        => 'venue_map_scale',
		);
	}

	/**
	 * Renames the settings that changed name in a version.
	 *
	 * Core reads the former name as a fallback for one release, so this is
	 * what lets that fallback be removed. A key already carrying its current
	 * name is left alone, which keeps the pass idempotent.
	 *
	 * @param string $version The fix version, "0.36.0" or "0.38.0".
	 *
	 * @return void
	 */
	private function migrate_renamed_settings( string $version ): void {
		$settings = get_option( Settings::OPTION_NAME, array() );

		if ( ! is_array( $settings ) ) {
			return;
		}

		$changed = false;

		foreach ( $this->get_renamed_settings( $version ) as $former => $current ) {
			if ( ! array_key_exists( $former, $settings ) ) {
				continue;
			}

			// A value already written under the current name wins; the stale
			// one is just dropped.
			if ( ! array_key_exists( $current, $settings ) ) {
				$settings[ $current ] = $settings[ $former ];
			}

			unset( $settings[ $former ] );
			$changed = true;
		}

		if ( $changed ) {
			update_option( Settings::OPTION_NAME, $settings );
		}
	}

	/**
	 * Renames the event post meta keys that changed name in 0.36.0.
	 *
	 * Rows already carrying the current name are left in place, and a former
	 * row is dropped rather than overwriting one.
	 *
	 * @return void
	 */
	private function migrate_renamed_post_meta(): void {
		global $wpdb;

		$meta_keys = array(
			'gatherpress_max_attendance_limit' => 'gatherpress_capacity',
			'gatherpress_max_guest_limit'      => 'gatherpress_guest_limit',
		);

		foreach ( $meta_keys as $former => $current ) {
			// Drop a former row wherever the current name already answers, so
			// the rename below cannot produce two rows for one post.
			// No AS before the aliases: SQLite sites can't run the DELETE with it.
			$wpdb->query(
				$wpdb->prepare(
					"DELETE former FROM {$wpdb->postmeta} former
					INNER JOIN {$wpdb->postmeta} active
						ON active.post_id = former.post_id AND active.meta_key = %s
					WHERE former.meta_key = %s",
					$current,
					$former
				)
			);

			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET meta_key = %s WHERE meta_key = %s',
					$wpdb->postmeta,
					$current,
					$former
				)
			);
		}
	}

	/**
	 * Renames the network-level copies of the settings that changed in a version.
	 *
	 * Two things live in site meta rather than in a site's own options, so
	 * `switch_to_blog()` does not reach them and the per-site loop in `fix()`
	 * would miss both: the network's own settings values, and the list naming
	 * which options subsites inherit. A stale entry in that list means a
	 * renamed option quietly stops being inherited network-wide.
	 *
	 * Runs once per request for each version rather than once per site, and
	 * is idempotent either way.
	 *
	 * @param string $version The fix version, "0.36.0" or "0.38.0".
	 *
	 * @return void
	 */
	private function migrate_renamed_network_settings( string $version ): void {
		if ( ! is_multisite() || ! empty( $this->migrated_network_settings[ $version ] ) ) {
			return;
		}

		$this->migrated_network_settings[ $version ] = true;

		$renamed = $this->get_renamed_settings( $version );
		$values  = get_site_option( Settings::OPTION_NAME, array() );

		if ( is_array( $values ) ) {
			$changed = false;

			foreach ( $renamed as $former => $current ) {
				if ( ! array_key_exists( $former, $values ) ) {
					continue;
				}

				if ( ! array_key_exists( $current, $values ) ) {
					$values[ $current ] = $values[ $former ];
				}

				unset( $values[ $former ] );
				$changed = true;
			}

			if ( $changed ) {
				update_site_option( Settings::OPTION_NAME, $values );
			}
		}

		$config = get_site_option( 'gatherpress_network_settings', array() );

		if ( ! is_array( $config ) || ! is_array( $config['inherited'] ?? null ) ) {
			return;
		}

		$inherited = array();

		foreach ( $config['inherited'] as $option ) {
			$inherited[] = $renamed[ $option ] ?? $option;
		}

		$inherited = array_values( array_unique( $inherited ) );

		if ( $inherited !== $config['inherited'] ) {
			$config['inherited'] = $inherited;

			update_site_option( 'gatherpress_network_settings', $config );
		}
	}

	/**
	 * Drops the literal "to" separator saved on Event Date blocks.
	 *
	 * The block used to default `separator` to the English string "to", and
	 * both the renderer and the editor special-cased that value back into a
	 * translated one. 0.36.0 dropped the special case: the default is empty
	 * now, and "to" is an ordinary custom separator that gets shown as typed.
	 *
	 * That leaves blocks saved under the old default stuck on English. Removing
	 * the attribute puts them back on the empty default, which is what gets
	 * translated. A separator anybody actually chose is left alone, because
	 * only the exact former default is removed.
	 *
	 * Scoped to events, templates and template parts, which is everywhere the
	 * block is placed.
	 *
	 * @return void
	 */
	private function migrate_event_date_separator(): void {
		global $wpdb;

		$post_types = array( Event::POST_TYPE, 'wp_template', 'wp_template_part' );
		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );

		$posts = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT ID, post_content FROM {$wpdb->posts}
				WHERE post_type IN ( {$placeholders} )
				AND post_content LIKE %s",
				array_merge( $post_types, array( '%' . $wpdb->esc_like( 'gatherpress/event-date' ) . '%' ) )
			)
		);

		foreach ( $posts as $post ) {
			$updated = false;
			$blocks  = $this->drop_event_date_separator( parse_blocks( $post->post_content ), $updated );

			if ( ! $updated ) {
				continue;
			}

			$wpdb->update(
				$wpdb->posts,
				array( 'post_content' => serialize_blocks( $blocks ) ),
				array( 'ID' => $post->ID ),
				array( '%s' ),
				array( '%d' )
			);
		}
	}

	/**
	 * Walks parsed blocks removing the former default separator.
	 *
	 * @param array $blocks  Parsed blocks.
	 * @param bool  $updated Set to true when anything was removed.
	 *
	 * @return array The blocks, with the attribute dropped where it applied.
	 */
	private function drop_event_date_separator( array $blocks, bool &$updated ): array {
		foreach ( $blocks as $index => $block ) {
			if (
				'gatherpress/event-date' === ( $block['blockName'] ?? '' )
				&& 'to' === ( $block['attrs']['separator'] ?? null )
			) {
				unset( $blocks[ $index ]['attrs']['separator'] );

				$updated = true;
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				$blocks[ $index ]['innerBlocks'] = $this->drop_event_date_separator(
					$block['innerBlocks'],
					$updated
				);
			}
		}

		return $blocks;
	}

	/**
	 * Fixes specific data issues that changed in 0.29.0 of the plugin.
	 *
	 * @return void
	 */
	private function fix__0_29_0(): void {
		global $wpdb;

		// Fix custom tables.
		$old_table_events = $wpdb->prefix . 'gp_events';
		$new_table_events = $wpdb->prefix . 'gatherpress_events';
		$old_table_rsvps  = $wpdb->prefix . 'gp_rsvps';
		$new_table_rsvps  = $wpdb->prefix . 'gatherpress_rsvps';

		$tables_to_check = array(
			$old_table_events => $new_table_events,
			$old_table_rsvps  => $new_table_rsvps
		);

		foreach ( $tables_to_check as $old_table => $new_table ) {
			$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old_table ) );

			if ( $table_exists ) {
				$sql = $wpdb->prepare(
					'RENAME TABLE %i TO %i;',
					$old_table,
					$new_table
				);

				$wpdb->query( $sql );
			}
		}

		// Fix event post type.
		$old_post_type = 'gp_event';
		$new_post_type = 'gatherpress_event';
		$sql           = $wpdb->prepare(
			'UPDATE %i SET post_type = %s WHERE post_type = %s',
			$wpdb->posts,
			$new_post_type,
			$old_post_type
		);

		$wpdb->query( $sql );

		// Fix venue post type.
		$old_post_type = 'gp_venue';
		$new_post_type = 'gatherpress_venue';
		$sql           = $wpdb->prepare(
			'UPDATE %i SET post_type = %s WHERE post_type = %s',
			$wpdb->posts,
			$new_post_type,
			$old_post_type
		);

		$wpdb->query( $sql );

		// Fix post meta.
		$meta_keys = [
			'max_guest_limit',
			'enable_anonymous_rsvp',
			'enable_initial_decline',
			'online_event_link',
			'venue_information',
		];

		foreach ( $meta_keys as $key ) {
			$sql = $wpdb->prepare(
				'UPDATE %i SET meta_key = %s WHERE meta_key = %s',
				$wpdb->postmeta,
				'gatherpress_' . $key,
				$key
			);

			$wpdb->query( $sql );
		}

		// Fix topic taxonomy.
		$old_taxonomy = 'gp_topic';
		$new_taxonomy = 'gatherpress_topic';
		$sql          = $wpdb->prepare(
			'UPDATE %i SET taxonomy = %s WHERE taxonomy = %s',
			$wpdb->term_taxonomy,
			$new_taxonomy,
			$old_taxonomy
		);

		$wpdb->query( $sql );

		// Fix venue taxonomy.
		$old_taxonomy = '_gp_venue';
		$new_taxonomy = '_gatherpress_venue';
		$sql          = $wpdb->prepare(
			'UPDATE %i SET taxonomy = %s WHERE taxonomy = %s',
			$wpdb->term_taxonomy,
			$new_taxonomy,
			$old_taxonomy
		);

		$wpdb->query( $sql );

		// Fix user meta.
		$meta_keys = [
			'gp_date_format'          => 'gatherpress_date_format',
			'gp_event_updates_opt_in' => 'gatherpress_event_updates_opt_in',
			'gp_time_format'          => 'gatherpress_time_format',
			'gp_timezone'             => 'gatherpress_timezone',
		];

		foreach ( $meta_keys as $old_meta_key => $new_meta_key ) {
			$sql = $wpdb->prepare(
				'UPDATE %i SET meta_key = %s WHERE meta_key = %s',
				$wpdb->usermeta,
				$new_meta_key,
				$old_meta_key
			);

			$wpdb->query( $sql );
		}

		// Fix options.
		$option_names = $wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'gp_%'");

		foreach ( $option_names as $option_name ) {
			// Remove 'gp_' prefix and prepend 'gatherpress_'.
			$new_option_name = 'gatherpress_' . substr( $option_name, 3 );
			$sql             = $wpdb->prepare(
				'UPDATE %i SET option_name = %s WHERE option_name = %s',
				$wpdb->options,
				$new_option_name,
				$option_name
			);

			$wpdb->query( $sql );
		}
	}

	/**
	 * Fixes specific data issues that changed in 0.30.0 of the plugin.
	 *
	 * @return void
	 */
	private function fix__0_30_0(): void {
		global $wpdb;

		// Fix custom tables.
		$rsvp_table_name = $wpdb->prefix . 'gatherpress_rsvps';
		$sql             = $wpdb->prepare( "SHOW TABLES LIKE %s", $rsvp_table_name );
		$result          = $wpdb->get_var( $sql );

		if ( $result === $rsvp_table_name ) {
			$rsvp_query         = Rsvp_Query::get_instance();
			$rsvps              = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT post_id, user_id, timestamp, status, guests, anonymous FROM %i',
					$rsvp_table_name
				),
				ARRAY_A
			);
			$grouped_by_post_id = [];

			foreach ( $rsvps as $key => $item ) {
				$post_id = $item['post_id'];

				if ( ! isset ( $grouped_by_post_id[ $post_id ] ) ) {
					$grouped_by_post_id[ $post_id ] = [];
				}

				$grouped_by_post_id[ $post_id ][] = $item;
			}

			foreach ( $grouped_by_post_id as $post_id => $items ) {
				$rsvp_object = new Rsvp( $post_id );

				foreach ( $items as $item ) {
					$rsvp_object->save( $item['user_id'], $item['status'], $item['anonymous'], $item['guests'] );
					$rsvp_comment = $rsvp_query->get_rsvp(
						array(
							'post_id' => $item['post_id'],
							'user_id' => $item['user_id'],
						)
					);

					if ( $rsvp_comment ) {
						wp_update_comment(
							array(
								'comment_ID'       => $rsvp_comment->comment_ID,
								'comment_date'     => $item['timestamp'],
								'comment_date_gmt' => get_gmt_from_date( $item['timestamp'] ),
							)
						);
					}
				}
			}

			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $rsvp_table_name ) );
		}

		// Update venue post meta to include latitude and longitude values.
		$meta_key = 'gatherpress_venue_information';

		$query = $wpdb->prepare(
			"SELECT post_id, meta_value FROM $wpdb->postmeta WHERE meta_key = %s",
			$meta_key
		);

		$results = $wpdb->get_results( $query );

		if ( ! empty( $results ) ) {
			foreach ( $results as $result ) {
				$post_id    = $result->post_id;
				$meta_value = $result->meta_value;
				$meta_value = json_decode( $meta_value );

				if (
					is_object( $meta_value ) &&
					( empty( $meta_value->latitude ) || empty( $meta_value->longitude ) ) &&
					! empty( $meta_value->fullAddress )
				) {
					$geolocation = wp_safe_remote_get(
						'https://nominatim.openstreetmap.org/search?q=' . urlencode( $meta_value->fullAddress ) . '&format=geojson'
					);

					if ( ! is_wp_error( $geolocation ) ) {
						$body = wp_remote_retrieve_body( $geolocation );
						$data = json_decode( $body );

						if ( ! empty( $data ) && isset( $data->features[0]->geometry->coordinates ) ) {
							$coordinates = $data->features[0]->geometry->coordinates;
							$latitude    = $coordinates[1];
							$longitude   = $coordinates[0];

							$meta_value->latitude  = $latitude;
							$meta_value->longitude = $longitude;

							update_post_meta( $post_id, 'gatherpress_venue_information', json_encode( $meta_value ) );
						}
					}
				}
			}
		}

		// Fix options.
		$sql = $wpdb->prepare(
			'UPDATE %i SET option_name = %s WHERE option_name = %s',
			$wpdb->options,
			'gatherpress_suppress_site_notification',
			'gatherpress_suppress_membership_notification'
		);

		$wpdb->query( $sql );
	}

	/**
	 * Fixes specific data issues that changed in 0.31.0 of the plugin.
	 *
	 * @return void
	 */
	private function fix__0_31_0(): void {
		// Add datetime meta and resave.
		$batch_size = 100;
		$paged      = 1;

		do {
			$args  = array(
				'post_type'      => 'gatherpress_event',
				'posts_per_page' => $batch_size,
				'paged'          => $paged,
				'fields'         => 'ids',
			);
			$query = new WP_Query( $args );

			if ( ! $query->have_posts() ) {
				break;
			}

			foreach ( $query->posts as $post_id ) {
				if ( get_post_meta( $post_id, 'gatherpress_datetime', true ) ) {
					continue;
				}

				$event = new Event( $post_id );
				$data  = $event->get_datetime();
				$meta  = json_encode (
					array(
						'dateTimeStart' => $data['datetime_start'],
						'dateTimeEnd'   => $data['datetime_end'],
						'timezone'      => $data['timezone'],

					)
				);

				update_post_meta( $post_id, 'gatherpress_datetime', $meta );

				$event->save_datetimes( $data );
			}

			wp_reset_postdata();

			$paged++;
		} while ( $query->have_posts() );
	}

	/**
	 * Fixes specific data issues that changed in 0.32.0 of the plugin.
	 *
	 * @return void
	 */
	private function fix__0_32_0(): void {
		global $wpdb;

		$rsvp_template     = file_get_contents( GATHERPRESS_ALPHA_CORE_PATH . '/includes/templates/rsvp-0.32.0.html' );
		$response_template = file_get_contents( GATHERPRESS_ALPHA_CORE_PATH . '/includes/templates/rsvp-response-0.32.0.html' );

		$wpdb->query( $wpdb->prepare( "
			UPDATE {$wpdb->posts}
			SET post_content = REPLACE(post_content, '<!-- wp:gatherpress/rsvp /-->', %s)
			WHERE post_type = 'gatherpress_event'
		", $rsvp_template ) );

		$wpdb->query( $wpdb->prepare( "
			UPDATE {$wpdb->posts}
			SET post_content = REPLACE(post_content, '<!-- wp:gatherpress/rsvp-response /-->', %s)
			WHERE post_type = 'gatherpress_event'
		", $response_template ) );
	}

	/**
	 * Fixes specific data issues that changed in 0.33.0 of the plugin.
	 *
	 * @return void
	 */
	private function fix__0_33_0(): void {
		global $wpdb;

		$add_to_calendar_template = file_get_contents( GATHERPRESS_ALPHA_CORE_PATH . '/includes/templates/add-to-calendar-0.33.0.html' );

		$wpdb->query( $wpdb->prepare( "
			UPDATE {$wpdb->posts}
			SET post_content = REPLACE(post_content, '<!-- wp:gatherpress/add-to-calendar /-->', %s)
			WHERE post_type = 'gatherpress_event'
		", $add_to_calendar_template ) );

		// Fix CSS class names that changed in 0.33.0.
		$this->fix_css_class_names__0_33_0();

		// Replace deprecated blocks using parse/serialize approach (same as class name replacements).
		$this->replace_deprecated_blocks();

		delete_option( 'gatherpress_suppress_site_notification' );
		delete_option( 'gatherpress_flush_rewrite_rules_flag' );
	}

	/**
	 * Fixes CSS class names that changed in 0.33.0 of the plugin.
	 *
	 * Updates stored block content in the database to use the new CSS class naming conventions.
	 * This is necessary because block content is serialized and stored in the database,
	 * so old class names would persist without this migration.
	 *
	 * @return void
	 */
	private function fix_css_class_names__0_33_0(): void {
		global $wpdb;


		// Define class name mappings for safe replacement.
		// Note: Order matters! More specific patterns should come first to avoid conflicts.
		$class_mappings = array(
			// Modal trigger classes (action-like to component pattern).
			'gatherpress--open-modal'        => 'gatherpress-modal--trigger-open',
			'gatherpress--close-modal'       => 'gatherpress-modal--trigger-close',

			// Modal identifier classes (modifier to component pattern).
			'gatherpress--is-rsvp-modal'     => 'gatherpress-modal--type-rsvp',
			'gatherpress--is-login-modal'    => 'gatherpress-modal--type-login',

			// Visibility classes (negative to positive form).
			'gatherpress--is-not-visible'    => 'gatherpress--is-hidden',

			// Field type classes (type-prefix to component pattern).
			'gatherpress-field-type-checkbox' => 'gatherpress-form-field--checkbox',
			'gatherpress-field-type-radio'    => 'gatherpress-form-field--radio',
			'gatherpress-field-type-text'     => 'gatherpress-form-field--text',
			'gatherpress-field-type-email'    => 'gatherpress-form-field--email',
			'gatherpress-field-type-textarea' => 'gatherpress-form-field--textarea',
			'gatherpress-field-type-number'   => 'gatherpress-form-field--number',
			'gatherpress-field-type-url'      => 'gatherpress-form-field--url',
			'gatherpress-field-type-tel'      => 'gatherpress-form-field--tel',
			'gatherpress-field-type-select'   => 'gatherpress-form-field--select',
			'gatherpress-field-type-hidden'   => 'gatherpress-form-field--hidden',

			// RSVP state classes (action-like to state-like).
			'gatherpress--rsvp-attending'     => 'gatherpress--is-attending',
			'gatherpress--rsvp-waiting-list'  => 'gatherpress--is-waiting-list',
			'gatherpress--rsvp-not-attending' => 'gatherpress--is-not-attending',

			// RSVP action classes.
			'gatherpress--empty-rsvp'         => 'gatherpress-rsvp-response--no-responses',
			'gatherpress--update-rsvp'        => 'gatherpress-rsvp--trigger-update',
		);

		// Update post content for all post types that might contain GatherPress blocks.
		$post_types = array( 'gatherpress_event', 'page', 'post', 'wp_template', 'wp_template_part', 'wp_block' );

		// First, handle regular content with string replacement
		foreach ( $class_mappings as $old_class => $new_class ) {
			$replacement_patterns = $this->build_class_replacement_patterns( $old_class, $new_class );

			foreach ( $post_types as $post_type ) {
				foreach ( $replacement_patterns as $old_pattern => $new_pattern ) {
					// Skip serialized patterns - we'll handle those separately
					if ( false !== strpos( $old_pattern, 'u002d' ) ) {
						continue;
					}

					$sql = $wpdb->prepare(
						"UPDATE {$wpdb->posts}
						SET post_content = REPLACE(post_content, %s, %s)
						WHERE post_type = %s
						AND post_content LIKE %s",
						$old_pattern,
						$new_pattern,
						$post_type,
						'%' . $wpdb->esc_like( $old_pattern ) . '%'
					);

					$wpdb->query( $sql );
				}
			}
		}

		// Now handle serializedInnerBlocks using proper WordPress functions
		$this->fix_serialized_inner_blocks( $class_mappings );
	}

	/**
	 * Build replacement patterns for CSS class names.
	 *
	 * @param string $old_class The old class name to replace.
	 * @param string $new_class The new class name to use.
	 * @return array An associative array of old pattern => new pattern replacements.
	 */
	private function build_class_replacement_patterns( $old_class, $new_class ) {
		$patterns = array();

		// Based on exact patterns found in database content:
		// className: \\\u0022className\\\u0022:\\\u0022gatherpress\u002d\u002dopen-modal\\\u0022
		// div class: gatherpress\u002d\u002dopen-modal\\\u0022

		// Pattern 1: className attribute in block comments within serializedInnerBlocks
		// Format: gatherpress\u002d\u002dopen-modal
		$old_escaped = str_replace( '--', '\\u002d\\u002d', $old_class );
		$new_escaped = str_replace( '--', '\\u002d\\u002d', $new_class );
		$patterns["\\\\\\u0022className\\\\\\u0022:\\\\\\u0022{$old_escaped}\\\\\\u0022"] =
		          "\\\\\\u0022className\\\\\\u0022:\\\\\\u0022{$new_escaped}\\\\\\u0022";

		// Pattern 2: div class in rendered HTML within serializedInnerBlocks
		// Format: gatherpress\u002d\u002dopen-modal\\u0022 and gatherpress\u002d\u002dopen-modal\u0022
		$patterns["{$old_escaped}\\\\\\u0022"] = "{$new_escaped}\\\\\\u0022";
		$patterns["{$old_escaped}\\u0022"] = "{$new_escaped}\\u0022";
		$patterns[" {$old_escaped}\\\\\\u0022"] = " {$new_escaped}\\\\\\u0022";
		$patterns[" {$old_escaped}\\u0022"] = " {$new_escaped}\\u0022";

		// Pattern 3: serializedInnerBlocks will be handled separately with proper WordPress functions
		// No need for complex string replacement patterns here

		// Pattern 4: Regular unescaped patterns for rendered content
		$patterns["\"{$old_class}\""] = "\"{$new_class}\"";
		$patterns["'{$old_class}'"] = "'{$new_class}'";
		$patterns[" {$old_class} "] = " {$new_class} ";
		$patterns[" {$old_class}\""] = " {$new_class}\"";
		$patterns[" {$old_class}'"] = " {$new_class}'";

		return $patterns;
	}

	/**
	 * Fix class names in serialized inner blocks using WordPress functions.
	 *
	 * This method properly deserializes the inner blocks data, performs
	 * class name replacements on the actual PHP data structures, then
	 * re-serializes and saves the updated data.
	 *
	 * @param array $class_mappings Array of old_class => new_class mappings.
	 * @return void
	 */
	private function fix_serialized_inner_blocks( array $class_mappings ): void {
		global $wpdb;

		// Find posts with serializedInnerBlocks.
		$posts = $wpdb->get_results(
			"SELECT ID, post_content FROM {$wpdb->posts}
			WHERE post_content LIKE '%serializedInnerBlocks%'
			AND post_content LIKE '%gatherpress%'"
		);

		foreach ( $posts as $post ) {
			$content = $post->post_content;
			$updated = false;

			// Parse the post content as blocks.
			$blocks = parse_blocks( $content );

			// Recursively process blocks to find RSVP blocks.
			$updated_blocks = $this->update_rsvp_blocks_recursive( $blocks, $class_mappings, $updated );

			if ( $updated ) {
				// Re-serialize and save.
				$new_content = serialize_blocks( $updated_blocks );
				$wpdb->update(
					$wpdb->posts,
					array( 'post_content' => $new_content ),
					array( 'ID' => $post->ID ),
					array( '%s' ),
					array( '%d' )
				);
			}
		}
	}

	/**
	 * Recursively update RSVP blocks and their serialized inner blocks.
	 *
	 * @param array $blocks Array of block data.
	 * @param array $class_mappings Array of old_class => new_class mappings.
	 * @param bool  $updated Reference to track if any updates were made.
	 * @return array Updated blocks array.
	 */
	private function update_rsvp_blocks_recursive( array $blocks, array $class_mappings, bool &$updated ): array {
		foreach ( $blocks as &$block ) {
			// Process RSVP blocks with serializedInnerBlocks.
			if ( 'gatherpress/rsvp' === $block['blockName'] && ! empty( $block['attrs']['serializedInnerBlocks'] ) ) {
				$serialized_data = $block['attrs']['serializedInnerBlocks'];
				$original_data = $serialized_data;

				// CRITICAL: Replace OLD class names in the raw JSON string BEFORE parsing.
				// The issue is that the HTML content in the JSON has old class names,
				// even though the block attributes may have new ones.
				foreach ( $class_mappings as $old_class => $new_class ) {
					// Replace unescaped versions (in HTML content).
					$serialized_data = str_replace( $old_class, $new_class, $serialized_data );

					// Also replace escaped versions (in block attributes).
					$old_escaped = str_replace( '-', '\\u002d', $old_class );
					$new_escaped = str_replace( '-', '\\u002d', $new_class );
					$serialized_data = str_replace( $old_escaped, $new_escaped, $serialized_data );
				}

				// If we made replacements on the raw JSON string, save it back.
				if ( $serialized_data !== $original_data ) {
					$block['attrs']['serializedInnerBlocks'] = $serialized_data;
					$updated = true;
				}

				// LEGACY: Also process via parse/serialize for block attribute updates.
				// (keeping this for backwards compatibility, though raw replacement should handle most cases).
				$inner_blocks_data = json_decode( $serialized_data, true );

				if ( is_array( $inner_blocks_data ) ) {
					$data_updated = false;

					foreach ( $inner_blocks_data as $status => $serialized_blocks ) {
						// Parse the serialized blocks.
						$status_blocks = parse_blocks( $serialized_blocks );

						// Update class names in these blocks (this handles edge cases).
						$updated_status_blocks = $this->update_class_names_in_blocks( $status_blocks, $class_mappings, $data_updated );

						if ( $data_updated ) {
							// Re-serialize the updated blocks.
							$inner_blocks_data[ $status ] = serialize_blocks( $updated_status_blocks );
							$updated = true;
						}
					}

					if ( $data_updated ) {
						// Update the serializedInnerBlocks attribute.
						$block['attrs']['serializedInnerBlocks'] = wp_json_encode( $inner_blocks_data );
					}
				}
			}

			// Recursively process inner blocks.
			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = $this->update_rsvp_blocks_recursive( $block['innerBlocks'], $class_mappings, $updated );
			}
		}

		return $blocks;
	}

	/**
	 * Update class names in blocks array.
	 *
	 * @param array $blocks Array of block data.
	 * @param array $class_mappings Array of old_class => new_class mappings.
	 * @param bool  $updated Reference to track if any updates were made.
	 * @return array Updated blocks array.
	 */
	private function update_class_names_in_blocks( array $blocks, array $class_mappings, bool &$updated ): array {
		foreach ( $blocks as &$block ) {
			// Update className attribute.
			if ( ! empty( $block['attrs']['className'] ) ) {
				$old_class = $block['attrs']['className'];
				$new_class = $old_class;

				foreach ( $class_mappings as $old => $new ) {
					if ( strpos( $new_class, $old ) !== false ) {
						$new_class = str_replace( $old, $new, $new_class );
					}
				}

				if ( $new_class !== $old_class ) {
					$block['attrs']['className'] = $new_class;
					$updated = true;
				}
			}

			// Recursively process inner blocks.
			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = $this->update_class_names_in_blocks( $block['innerBlocks'], $class_mappings, $updated );
			}
		}

		return $blocks;
	}

	/**
	 * Replace deprecated blocks with new block configurations.
	 *
	 * Replaces old blocks (rsvp-guest-count-input, rsvp-anonymous-checkbox)
	 * with the new form-field block using parse/serialize approach.
	 *
	 * @return void
	 */
	private function replace_deprecated_blocks(): void {
		global $wpdb;

		// Find posts that might have the old blocks.
		$posts = $wpdb->get_results(
			"SELECT ID, post_content FROM {$wpdb->posts}
			WHERE post_type = 'gatherpress_event'
			AND (post_content LIKE '%rsvp-guest-count-input%' OR post_content LIKE '%rsvp-anonymous-checkbox%')"
		);

		foreach ( $posts as $post ) {
			$content = $post->post_content;
			$updated = false;

			// Parse the post content as blocks.
			$blocks = parse_blocks( $content );

			// Recursively process blocks to replace deprecated ones.
			$updated_blocks = $this->replace_blocks_recursive( $blocks, $updated );

			if ( $updated ) {
				// Re-serialize and save.
				$new_content = serialize_blocks( $updated_blocks );
				$wpdb->update(
					$wpdb->posts,
					array( 'post_content' => $new_content ),
					array( 'ID' => $post->ID ),
					array( '%s' ),
					array( '%d' )
				);
			}
		}
	}

	/**
	 * Recursively replace deprecated blocks in blocks array and serializedInnerBlocks.
	 *
	 * @param array $blocks  Array of block data.
	 * @param bool  $updated Reference to track if any updates were made.
	 * @return array Updated blocks array.
	 */
	private function replace_blocks_recursive( array $blocks, bool &$updated ): array {
		foreach ( $blocks as &$block ) {
			// Replace deprecated blocks.
			if ( 'gatherpress/rsvp-guest-count-input' === $block['blockName'] ) {
				$block['blockName'] = 'gatherpress/form-field';
				$block['attrs'] = array(
					'className'     => 'gatherpress-rsvp-field-guests',
					'fieldType'     => 'number',
					'fieldName'     => 'gatherpress_rsvp_guests',
					'label'         => 'Number of guests?',
					'placeholder'   => '0',
					'minValue'      => 0,
					'inlineLayout'  => true,
					'fieldWidth'    => 10,
					'inputPadding'  => 5,
					'autocomplete'  => 'off',
				);
				$updated = true;
			} elseif ( 'gatherpress/rsvp-anonymous-checkbox' === $block['blockName'] ) {
				$block['blockName'] = 'gatherpress/form-field';
				$block['attrs'] = array(
					'className'    => 'gatherpress-rsvp-field-anonymous',
					'fieldType'    => 'checkbox',
					'fieldName'    => 'gatherpress_rsvp_anonymous',
					'label'        => 'List me as anonymous.',
					'autocomplete' => 'off',
				);
				$updated = true;
			}

			// Process RSVP blocks with serializedInnerBlocks (same pattern as class name replacement).
			if ( 'gatherpress/rsvp' === $block['blockName'] && ! empty( $block['attrs']['serializedInnerBlocks'] ) ) {
				$serialized_data = $block['attrs']['serializedInnerBlocks'];
				$inner_blocks_data = json_decode( $serialized_data, true );

				if ( is_array( $inner_blocks_data ) ) {
					$data_updated = false;

					foreach ( $inner_blocks_data as $status => $serialized_blocks ) {
						// Parse the serialized blocks.
						$status_blocks = parse_blocks( $serialized_blocks );

						// Replace deprecated blocks in these blocks.
						$updated_status_blocks = $this->replace_blocks_in_inner( $status_blocks, $data_updated );

						if ( $data_updated ) {
							// Re-serialize the updated blocks.
							$inner_blocks_data[ $status ] = serialize_blocks( $updated_status_blocks );
							$updated = true;
						}
					}

					if ( $data_updated ) {
						// Update the serializedInnerBlocks attribute.
						$block['attrs']['serializedInnerBlocks'] = wp_json_encode( $inner_blocks_data );
					}
				}
			}

			// Recursively process inner blocks.
			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = $this->replace_blocks_recursive( $block['innerBlocks'], $updated );
			}
		}

		return $blocks;
	}

	/**
	 * Replace deprecated blocks in inner blocks array (for serializedInnerBlocks).
	 *
	 * @param array $blocks  Array of block data.
	 * @param bool  $updated Reference to track if any updates were made.
	 * @return array Updated blocks array.
	 */
	private function replace_blocks_in_inner( array $blocks, bool &$updated ): array {
		foreach ( $blocks as &$block ) {
			// Replace deprecated blocks.
			if ( 'gatherpress/rsvp-guest-count-input' === $block['blockName'] ) {
				$block['blockName'] = 'gatherpress/form-field';
				$block['attrs'] = array(
					'className'     => 'gatherpress-rsvp-field-guests',
					'fieldType'     => 'number',
					'fieldName'     => 'gatherpress_rsvp_guests',
					'label'         => 'Number of guests?',
					'placeholder'   => '0',
					'minValue'      => 0,
					'inlineLayout'  => true,
					'fieldWidth'    => 10,
					'inputPadding'  => 5,
					'autocomplete'  => 'off',
				);
				$updated = true;
			} elseif ( 'gatherpress/rsvp-anonymous-checkbox' === $block['blockName'] ) {
				$block['blockName'] = 'gatherpress/form-field';
				$block['attrs'] = array(
					'className'    => 'gatherpress-rsvp-field-anonymous',
					'fieldType'    => 'checkbox',
					'fieldName'    => 'gatherpress_rsvp_anonymous',
					'label'        => 'List me as anonymous.',
					'autocomplete' => 'off',
				);
				$updated = true;
			}

			// Recursively process inner blocks.
			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = $this->replace_blocks_in_inner( $block['innerBlocks'], $updated );
			}
		}

		return $blocks;
	}

	/**
	 * Fixes specific data issues that changed in 0.34.0 of the plugin.
	 *
	 * Migrates the deprecated `gatherpress/events-list` block to the new
	 * `gatherpress-event-query` variation of `core/query`.
	 *
	 * @return void
	 */
	private function fix__0_34_0(): void {
		$this->migrate_settings_to_flat();
		$this->replace_events_list_block();
		$this->replace_venue_block();
		$this->replace_online_event_block();
		$this->migrate_venue_information_to_flat();
	}

	/**
	 * Migrates the JSON `gatherpress_venue_information` meta blob into individual
	 * venue meta keys.
	 *
	 * Pre-0.34.0 GatherPress stored the venue address, phone, website, latitude,
	 * and longitude as a JSON-encoded string under `gatherpress_venue_information`.
	 *
	 * In 0.34.0 those become individual editor-writable meta keys
	 * (`gatherpress_full_address`, `gatherpress_phone_number`, `gatherpress_website`,
	 * `gatherpress_latitude`, `gatherpress_longitude`) so they can be bound to
	 * blocks via `core/post-meta` block bindings without an intermediate JSON
	 * parse step.
	 *
	 * For each venue post that still carries the JSON blob this method:
	 * - Decodes the JSON,
	 * - Writes any non-empty fields to the new individual meta keys
	 *   (without overwriting values the new editor has already saved),
	 * - Deletes the original JSON blob.
	 *
	 * @return void
	 */
	private function migrate_venue_information_to_flat(): void {
		global $wpdb;

		// Map JSON keys to the new individual meta keys.
		$field_map = array(
			'fullAddress' => 'gatherpress_address',
			'latitude'    => 'gatherpress_latitude',
			'longitude'   => 'gatherpress_longitude',
			'phoneNumber' => 'gatherpress_phone',
			'website'     => 'gatherpress_website',
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s",
				'gatherpress_venue_information'
			)
		);

		foreach ( $rows as $row ) {
			$post_id = (int) $row->post_id;
			$decoded = json_decode( (string) $row->meta_value, true );

			if ( is_array( $decoded ) ) {
				foreach ( $field_map as $json_key => $meta_key ) {
					if ( ! isset( $decoded[ $json_key ] ) ) {
						continue;
					}

					$value = (string) $decoded[ $json_key ];

					if ( '' === $value ) {
						continue;
					}

					// Don't overwrite values the new editor has already written.
					if ( '' !== (string) get_post_meta( $post_id, $meta_key, true ) ) {
						continue;
					}

					update_post_meta( $post_id, $meta_key, $value );
				}
			}

			delete_post_meta( $post_id, 'gatherpress_venue_information' );
		}
	}

	/**
	 * Migrates settings from nested gatherpress_* options to a single flat
	 * gatherpress_settings option.
	 *
	 * Finds all gatherpress_* options that contain serialized nested arrays
	 * (the old section/option structure) and flattens them into
	 * gatherpress_settings. Also renames URL keys for clarity.
	 *
	 * @return void
	 */
	private function migrate_settings_to_flat(): void {
		global $wpdb;

		$new_settings = get_option( Settings::OPTION_NAME, array() );

		// Key renames: old key => new key.
		$key_renames = array(
			'events' => 'events_url',
			'venues' => 'venues_url',
			'topics' => 'topics_url',
		);

		// Options to skip — these are not legacy settings options.
		$skip_options = array(
			Settings::OPTION_NAME,
			'gatherpress_alpha_last_version',
		);

		// Find all gatherpress_* options.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$option_names = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s',
				$wpdb->options,
				'gatherpress\_%'
			)
		);

		$old_options = array();

		foreach ( $option_names as $option_name ) {
			if ( in_array( $option_name, $skip_options, true ) ) {
				continue;
			}

			$value = get_option( $option_name );

			// Only migrate options with nested array data (the old section/option structure).
			if ( ! is_array( $value ) ) {
				continue;
			}

			// Check if it's a nested structure (arrays within arrays).
			$is_nested = false;

			foreach ( $value as $section_value ) {
				if ( is_array( $section_value ) ) {
					$is_nested = true;
					break;
				}
			}

			if ( ! $is_nested ) {
				continue;
			}

			// Flatten the nested sections into the new settings.
			foreach ( $value as $options ) {
				if ( ! is_array( $options ) ) {
					continue;
				}

				foreach ( $options as $key => $val ) {
					$new_key = $key_renames[ $key ] ?? $key;

					// Only migrate if not already set in the new option.
					if ( ! isset( $new_settings[ $new_key ] ) ) {
						$new_settings[ $new_key ] = $val;
					}
				}
			}

			$old_options[] = $option_name;
		}

		if ( ! empty( $old_options ) ) {
			// Strip values that match defaults to keep the option lean.
			$settings_instance = Settings::get_instance();

			foreach ( $new_settings as $key => $value ) {
				if ( $value === $settings_instance->get_flat_default( $key ) ) {
					unset( $new_settings[ $key ] );
				}
			}

			update_option( Settings::OPTION_NAME, $new_settings );

			// Clean up old options.
			foreach ( $old_options as $option_name ) {
				delete_option( $option_name );
			}
		}
	}

	/**
	 * Replaces deprecated self-closing `gatherpress/online-event` blocks.
	 *
	 * The old online event block was self-closing (`<!-- wp:gatherpress/online-event /-->`).
	 * This method replaces it with the new version containing inner blocks
	 * for the online event link and icon.
	 *
	 * @return void
	 */
	private function replace_online_event_block(): void {
		global $wpdb;

		$post_types   = array( 'gatherpress_event' );
		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );

		// Find posts containing the old self-closing online event block.
		$query = $wpdb->prepare(
			"SELECT ID, post_content FROM {$wpdb->posts}
			WHERE post_type IN ({$placeholders})
			AND post_content LIKE %s",
			array_merge( $post_types, array( '%gatherpress/online-event /-->%' ) )
		);

		$posts = $wpdb->get_results( $query );

		if ( empty( $posts ) ) {
			return;
		}

		// Load the new online event template.
		$template_path = GATHERPRESS_ALPHA_CORE_PATH . '/includes/templates/online-event-0.34.0.html';
		$template      = file_get_contents( $template_path );

		if ( empty( $template ) ) {
			return;
		}

		foreach ( $posts as $post ) {
			$content = $post->post_content;
			$blocks  = parse_blocks( $content );
			$updated = false;

			$updated_blocks = $this->replace_online_event_block_recursive( $blocks, $template, $updated );

			if ( $updated ) {
				$new_content = serialize_blocks( $updated_blocks );
				$wpdb->update(
					$wpdb->posts,
					array( 'post_content' => $new_content ),
					array( 'ID' => $post->ID ),
					array( '%s' ),
					array( '%d' )
				);
			}
		}
	}

	/**
	 * Recursively replaces self-closing `gatherpress/online-event` blocks in a block array.
	 *
	 * Only replaces online event blocks that have no inner blocks (self-closing).
	 * Online event blocks that already contain inner blocks are left unchanged.
	 *
	 * @param array  $blocks   Array of parsed block data.
	 * @param string $template The new online event HTML template.
	 * @param bool   $updated  Reference to track if any updates were made.
	 * @return array Updated blocks array.
	 */
	private function replace_online_event_block_recursive( array $blocks, string $template, bool &$updated ): array {
		$new_blocks = array();

		foreach ( $blocks as $block ) {
			if ( 'gatherpress/online-event' === $block['blockName'] && empty( $block['innerBlocks'] ) ) {
				// Replace self-closing online event block with the new template.
				$replacement_blocks = parse_blocks( $template );

				foreach ( $replacement_blocks as $replacement_block ) {
					if ( ! empty( $replacement_block['blockName'] ) ) {
						$new_blocks[] = $replacement_block;
					}
				}

				$updated = true;
			} else {
				// Recursively process inner blocks.
				if ( ! empty( $block['innerBlocks'] ) ) {
					$block['innerBlocks'] = $this->replace_online_event_block_recursive( $block['innerBlocks'], $template, $updated );
				}

				$new_blocks[] = $block;
			}
		}

		return $new_blocks;
	}

	/**
	 * Replaces deprecated self-closing `gatherpress/venue` blocks.
	 *
	 * The old venue block was self-closing (`<!-- wp:gatherpress/venue /-->`).
	 * This method checks whether the post has an online event venue term and
	 * replaces the block with either the online event template or the physical
	 * venue template accordingly.
	 *
	 * @return void
	 */
	private function replace_venue_block(): void {
		global $wpdb;

		$post_types   = array( 'gatherpress_event', 'gatherpress_venue' );
		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );

		// Find posts that reference a gatherpress/venue block at all. This is only
		// a coarse candidate filter, it deliberately doesn't try to match the
		// self-closing form directly, since a self-closing block with non-default
		// attributes (e.g. `{"mapZoomLevel":14}`) breaks up the `venue /-->`
		// substring. The actual self-closing check happens below, on the parsed
		// blocks, where `empty( $block['innerBlocks'] )` is unaffected by attributes.
		$query = $wpdb->prepare(
			"SELECT ID, post_content FROM {$wpdb->posts}
			WHERE post_type IN ({$placeholders})
			AND post_content LIKE %s",
			array_merge( $post_types, array( '%gatherpress/venue%' ) )
		);

		$posts = $wpdb->get_results( $query );

		if ( empty( $posts ) ) {
			return;
		}

		// Load the venue, venue (no title), and online event templates.
		$venue_template_path     = GATHERPRESS_ALPHA_CORE_PATH . '/includes/templates/venue-0.34.0.html';
		$venue_template          = file_get_contents( $venue_template_path );
		$venue_no_title_path     = GATHERPRESS_ALPHA_CORE_PATH . '/includes/templates/venue-no-title-0.34.0.html';
		$venue_no_title_template = file_get_contents( $venue_no_title_path );
		$online_template_path    = GATHERPRESS_ALPHA_CORE_PATH . '/includes/templates/online-event-0.34.0.html';
		$online_template         = file_get_contents( $online_template_path );

		if ( empty( $venue_template ) || empty( $venue_no_title_template ) || empty( $online_template ) ) {
			return;
		}

		foreach ( $posts as $post ) {
			$content = $post->post_content;
			$blocks  = parse_blocks( $content );
			$updated = false;

			// Check if this post has the online-event venue term.
			$is_online = has_term( 'online-event', Venue::TAXONOMY, $post->ID );

			// Use the no-title venue template for venue CPT posts to avoid redundant title.
			if ( $is_online ) {
				$template = $online_template;
			} elseif ( Venue::POST_TYPE === get_post_type( $post->ID ) ) {
				$template = $venue_no_title_template;
			} else {
				$template = $venue_template;
			}

			$updated_blocks = $this->replace_venue_block_recursive( $blocks, $template, $updated );

			if ( $updated ) {
				$new_content = serialize_blocks( $updated_blocks );
				$wpdb->update(
					$wpdb->posts,
					array( 'post_content' => $new_content ),
					array( 'ID' => $post->ID ),
					array( '%s' ),
					array( '%d' )
				);
			}
		}
	}

	/**
	 * Recursively replaces self-closing `gatherpress/venue` blocks in a block array.
	 *
	 * Only replaces venue blocks that have no inner blocks (self-closing).
	 * Venue blocks that already contain inner blocks are left unchanged.
	 *
	 * @param array  $blocks   Array of parsed block data.
	 * @param string $template The new venue HTML template.
	 * @param bool   $updated  Reference to track if any updates were made.
	 * @return array Updated blocks array.
	 */
	private function replace_venue_block_recursive( array $blocks, string $template, bool &$updated ): array {
		$new_blocks = array();

		foreach ( $blocks as $block ) {
			if ( 'gatherpress/venue' === $block['blockName'] && empty( $block['innerBlocks'] ) ) {
				// Replace self-closing venue block with the new template.
				$replacement_blocks = parse_blocks( $template );

				foreach ( $replacement_blocks as $replacement_block ) {
					if ( ! empty( $replacement_block['blockName'] ) ) {
						$new_blocks[] = $replacement_block;
					}
				}

				$updated = true;
			} else {
				// Recursively process inner blocks.
				if ( ! empty( $block['innerBlocks'] ) ) {
					$block['innerBlocks'] = $this->replace_venue_block_recursive( $block['innerBlocks'], $template, $updated );
				}

				$new_blocks[] = $block;
			}
		}

		return $new_blocks;
	}

	/**
	 * Replaces deprecated `gatherpress/events-list` blocks with the Event Query variation.
	 *
	 * Searches post content for the old events-list block, extracts its attributes
	 * (type, maxNumberOfEvents), and replaces it with a `core/query` block using
	 * the `gatherpress-event-query` namespace and the default Event Query template.
	 *
	 * @return void
	 */
	private function replace_events_list_block(): void {
		global $wpdb;

		$post_types    = array( 'gatherpress_event', 'gatherpress_venue', 'page', 'post', 'wp_template', 'wp_template_part', 'wp_block' );
		$placeholders  = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );

		// Find posts containing the old events-list block.
		$query = $wpdb->prepare(
			"SELECT ID, post_content FROM {$wpdb->posts}
			WHERE post_type IN ({$placeholders})
			AND post_content LIKE %s",
			array_merge( $post_types, array( '%gatherpress/events-list%' ) )
		);

		$posts = $wpdb->get_results( $query );

		if ( empty( $posts ) ) {
			return;
		}

		// Load the Event Query template.
		$template_path = GATHERPRESS_ALPHA_CORE_PATH . '/includes/templates/events-list-0.34.0.html';
		$template      = file_get_contents( $template_path );

		if ( empty( $template ) ) {
			return;
		}

		foreach ( $posts as $post ) {
			$content = $post->post_content;
			$updated = false;

			// Parse the post content as blocks.
			$blocks = parse_blocks( $content );

			// Recursively replace events-list blocks.
			$updated_blocks = $this->replace_events_list_recursive( $blocks, $template, $updated );

			if ( $updated ) {
				$new_content = serialize_blocks( $updated_blocks );
				$wpdb->update(
					$wpdb->posts,
					array( 'post_content' => $new_content ),
					array( 'ID' => $post->ID ),
					array( '%s' ),
					array( '%d' )
				);
			}
		}
	}

	/**
	 * Recursively replaces `gatherpress/events-list` blocks in a block array.
	 *
	 * @param array  $blocks   Array of parsed block data.
	 * @param string $template The Event Query HTML template with placeholder tokens.
	 * @param bool   $updated  Reference to track if any updates were made.
	 * @return array Updated blocks array.
	 */
	private function replace_events_list_recursive( array $blocks, string $template, bool &$updated ): array {
		$new_blocks = array();

		foreach ( $blocks as $block ) {
			if ( 'gatherpress/events-list' === $block['blockName'] ) {
				$attrs         = $block['attrs'] ?? array();
				$event_options = $attrs['eventOptions'] ?? array();

				// Extract old attributes with defaults.
				$type              = ! empty( $attrs['type'] ) ? $attrs['type'] : 'upcoming';
				$max_number        = ! empty( $attrs['maxNumberOfEvents'] ) ? (int) $attrs['maxNumberOfEvents'] : 5;
				$date_format       = ! empty( $attrs['datetimeFormat'] ) ? $attrs['datetimeFormat'] : 'D, M j, Y, g:i a T';
				$order             = 'past' === $type ? 'desc' : 'asc';
				$event_query_type  = $type;

				// Extract taxonomy term IDs from full REST API response objects.
				$tax_query = $this->extract_tax_query( $attrs );

				// Extract display options with defaults matching the old block.
				$show_featured_image = isset( $event_options['showFeaturedImage'] ) ? (bool) $event_options['showFeaturedImage'] : true;
				$show_venue          = isset( $event_options['showVenue'] ) ? (bool) $event_options['showVenue'] : true;
				$show_rsvp           = isset( $event_options['showRsvp'] ) ? (bool) $event_options['showRsvp'] : true;
				$show_rsvp_response  = isset( $event_options['showRsvpResponse'] ) ? (bool) $event_options['showRsvpResponse'] : true;

				// Replace placeholder tokens in the template.
				$block_html = str_replace(
					array( '{{PER_PAGE}}', '{{ORDER}}', '{{EVENT_QUERY_TYPE}}', '{{DATE_FORMAT}}' ),
					array( $max_number, $order, $event_query_type, $date_format ),
					$template
				);

				// Parse the template into block structure.
				$replacement_blocks = parse_blocks( $block_html );

				// Inject taxQuery into the core/query block attributes if topics or venues were set.
				if ( ! empty( $tax_query ) ) {
					$replacement_blocks = $this->inject_tax_query( $replacement_blocks, $tax_query );
				}

				// Filter blocks based on display options.
				foreach ( $replacement_blocks as $replacement_block ) {
					// Skip empty/null blocks from parsing whitespace.
					if ( ! empty( $replacement_block['blockName'] ) ) {
						$filtered_block = $this->filter_event_query_blocks(
							$replacement_block,
							$show_featured_image,
							$show_venue,
							$show_rsvp,
							$show_rsvp_response
						);

						if ( is_array( $filtered_block ) && ! isset( $filtered_block['blockName'] ) ) {
							// Multiple blocks returned (unwrapped media-text children).
							foreach ( $filtered_block as $child_block ) {
								$new_blocks[] = $child_block;
							}
						} elseif ( ! empty( $filtered_block ) ) {
							$new_blocks[] = $filtered_block;
						}
					}
				}

				$updated = true;
			} else {
				// Recursively process inner blocks.
				if ( ! empty( $block['innerBlocks'] ) ) {
					$block['innerBlocks'] = $this->replace_events_list_recursive( $block['innerBlocks'], $template, $updated );
				}

				$new_blocks[] = $block;
			}
		}

		return $new_blocks;
	}

	/**
	 * Filters Event Query inner blocks based on old events-list display options.
	 *
	 * Removes or restructures blocks to match the display configuration
	 * from the deprecated events-list block. Walks through `innerContent`
	 * in sync with `innerBlocks` to preserve static HTML wrappers while
	 * correctly handling block removal and unwrapping.
	 *
	 * @param array $block               The block to filter.
	 * @param bool  $show_featured_image  Whether to show the featured image.
	 * @param bool  $show_venue           Whether to show the venue.
	 * @param bool  $show_rsvp            Whether to show the RSVP button.
	 * @param bool  $show_rsvp_response   Whether to show RSVP responses.
	 * @return array|null Filtered block, array of blocks (unwrapped), or null to remove.
	 */
	private function filter_event_query_blocks(
		array $block,
		bool $show_featured_image,
		bool $show_venue,
		bool $show_rsvp,
		bool $show_rsvp_response
	) {
		// Remove venue and online-event blocks if venue is not shown.
		// In the old events-list block, venue and online event shared the same display option.
		if ( ! $show_venue && ( 'gatherpress/venue' === $block['blockName'] || 'gatherpress/online-event' === $block['blockName'] ) ) {
			return null;
		}

		// Remove RSVP block if not shown.
		if ( ! $show_rsvp && 'gatherpress/rsvp' === $block['blockName'] ) {
			return null;
		}

		// Remove RSVP response and count blocks if not shown.
		if ( ! $show_rsvp_response ) {
			if ( 'gatherpress/rsvp-response' === $block['blockName'] || 'gatherpress/rsvp-count' === $block['blockName'] ) {
				return null;
			}
		}

		// Remove entire columns section if neither RSVP nor RSVP response is shown.
		if ( ! $show_rsvp && ! $show_rsvp_response && 'core/columns' === $block['blockName'] ) {
			return null;
		}

		// Handle media-text: unwrap to direct children if featured image is hidden.
		if ( ! $show_featured_image && 'core/media-text' === $block['blockName'] ) {
			// Return the filtered content inner blocks directly.
			$content_blocks = array();

			if ( ! empty( $block['innerBlocks'] ) ) {
				foreach ( $block['innerBlocks'] as $inner_block ) {
					// Filter each unwrapped child individually.
					$filtered = $this->filter_event_query_blocks(
						$inner_block,
						$show_featured_image,
						$show_venue,
						$show_rsvp,
						$show_rsvp_response
					);

					if ( null === $filtered ) {
						continue;
					}

					if ( is_array( $filtered ) && ! isset( $filtered['blockName'] ) ) {
						// Multiple blocks returned (nested unwrap).
						foreach ( $filtered as $child_block ) {
							$content_blocks[] = $child_block;
						}
					} else {
						$content_blocks[] = $filtered;
					}
				}
			}

			return $content_blocks;
		}

		// Recursively filter inner blocks while preserving innerContent structure.
		if ( ! empty( $block['innerBlocks'] ) ) {
			$filtered_inner    = array();
			$new_inner_content = array();
			$inner_block_index = 0;

			foreach ( $block['innerContent'] as $content_item ) {
				if ( null === $content_item ) {
					// This null corresponds to innerBlocks[$inner_block_index].
					if ( ! isset( $block['innerBlocks'][ $inner_block_index ] ) ) {
						++$inner_block_index;
						continue;
					}

					$inner_block = $block['innerBlocks'][ $inner_block_index ];
					++$inner_block_index;

					$result = $this->filter_event_query_blocks(
						$inner_block,
						$show_featured_image,
						$show_venue,
						$show_rsvp,
						$show_rsvp_response
					);

					if ( null === $result ) {
						// Block removed — skip this null entry.
						continue;
					}

					if ( is_array( $result ) && ! isset( $result['blockName'] ) ) {
						// Multiple blocks returned (unwrapped children).
						foreach ( $result as $child_block ) {
							$filtered_inner[]    = $child_block;
							$new_inner_content[] = null;
						}
					} else {
						$filtered_inner[]    = $result;
						$new_inner_content[] = null;
					}
				} else {
					// Static HTML string — preserve it.
					$new_inner_content[] = $content_item;
				}
			}

			$block['innerBlocks']  = $filtered_inner;
			$block['innerContent'] = $new_inner_content;
		}

		return $block;
	}

	/**
	 * Extracts taxonomy term IDs from old events-list block attributes.
	 *
	 * The old events-list block stored full REST API response objects for
	 * topics and venues. This method extracts just the term IDs needed
	 * for the new Event Query Loop's taxQuery attribute.
	 *
	 * @param array $attrs The old block attributes.
	 * @return array Associative array of taxonomy => term IDs, or empty array.
	 */
	private function extract_tax_query( array $attrs ): array {
		$tax_query = array();

		// Extract topic term IDs from full REST objects.
		if ( ! empty( $attrs['topics'] ) && is_array( $attrs['topics'] ) ) {
			$topic_ids = array_filter(
				array_map(
					static function ( $topic ) {
						return isset( $topic['id'] ) ? (int) $topic['id'] : 0;
					},
					$attrs['topics']
				)
			);

			if ( ! empty( $topic_ids ) ) {
				$tax_query[ Topic::TAXONOMY ] = array_values( $topic_ids );
			}
		}

		// Extract venue term IDs from full REST objects.
		if ( ! empty( $attrs['venues'] ) && is_array( $attrs['venues'] ) ) {
			$venue_ids = array_filter(
				array_map(
					static function ( $venue ) {
						return isset( $venue['id'] ) ? (int) $venue['id'] : 0;
					},
					$attrs['venues']
				)
			);

			if ( ! empty( $venue_ids ) ) {
				$tax_query[ Venue::TAXONOMY ] = array_values( $venue_ids );
			}
		}

		return $tax_query;
	}

	/**
	 * Injects taxQuery into the core/query block attributes.
	 *
	 * After parsing the template into blocks, this method finds the
	 * core/query block and adds the taxQuery attribute to its query
	 * configuration, enabling taxonomy-based filtering.
	 *
	 * @param array $blocks    Array of parsed blocks.
	 * @param array $tax_query Associative array of taxonomy => term IDs.
	 * @return array Updated blocks array with taxQuery injected.
	 */
	private function inject_tax_query( array $blocks, array $tax_query ): array {
		foreach ( $blocks as &$block ) {
			if ( 'core/query' === $block['blockName'] ) {
				$block['attrs']['query']['taxQuery'] = $tax_query;
				break;
			}
		}

		return $blocks;
	}

	/**
	 * Fixes specific data issues that changed in 0.35.0 of the plugin.
	 *
	 * Migrates the deprecated `gatherpress/icon` block to the WordPress core
	 * `core/icon` block that ships with WordPress 7.0, moves the venue map
	 * block's numeric width/height attributes to the core dimensions
	 * support (`style.dimensions`), and drops stored constrained inner
	 * layouts from venue blocks now that the block defaults to flow.
	 *
	 * @return void
	 */
	private function fix__0_35_0(): void {
		$this->replace_icon_blocks();
		$this->replace_icon_blocks_in_widgets();
		$this->migrate_venue_blocks();
		$this->migrate_venue_blocks_in_widgets();
		$this->migrate_rsvp_setting_values();
	}

	/**
	 * Normalizes the RSVP settings vocabulary to the enabled/disabled scheme.
	 *
	 * 0.35.0 renamed the stored values on the RSVP settings page so the whole
	 * page speaks one vocabulary. The `rsvp_mode` on/off variants become
	 * enabled/disabled, and the `rsvp_cleanup_switch` toggle moves off its
	 * generic on/off values:
	 *
	 *   - rsvp_mode:            all_on -> enabled, per_event_on -> per_event_enabled,
	 *                          per_event_off -> per_event_disabled (disabled kept).
	 *   - rsvp_cleanup_switch:  off -> disabled, on -> enabled.
	 *
	 * Both values live flat in the shared gatherpress_settings option. Absent
	 * or already-migrated values are left untouched, so the pass is idempotent.
	 *
	 * @return void
	 */
	private function migrate_rsvp_setting_values(): void {
		$settings = get_option( Settings::OPTION_NAME, array() );

		if ( ! is_array( $settings ) ) {
			return;
		}

		$changed = false;

		foreach ( $this->get_rsvp_setting_value_maps() as $key => $map ) {
			if ( isset( $settings[ $key ] ) && isset( $map[ $settings[ $key ] ] ) ) {
				$settings[ $key ] = $map[ $settings[ $key ] ];
				$changed          = true;
			}
		}

		if ( $changed ) {
			update_option( Settings::OPTION_NAME, $settings );
		}
	}

	/**
	 * RSVP settings values renamed in 0.35.0, keyed by the setting's 0.35.0 name.
	 *
	 * @return array<string, array<string, string>> Setting => former value => current value.
	 */
	private function get_rsvp_setting_value_maps(): array {
		return array(
			'rsvp_mode'           => array(
				'all_on'        => 'enabled',
				'per_event_on'  => 'per_event_enabled',
				'per_event_off' => 'per_event_disabled',
			),
			'rsvp_cleanup_switch' => array(
				'off' => 'disabled',
				'on'  => 'enabled',
			),
		);
	}

	/**
	 * Maps the icon set the `gatherpress/icon` block shipped to the closest
	 * equivalent in the WordPress 7.0 core icon library.
	 *
	 * Icon names in the core library are namespaced (`core/<slug>`).
	 *
	 * @return array Associative array of old icon => core icon name.
	 */
	private function get_icon_mappings(): array {
		return array(
			'admin-site-alt3' => 'core/external',
			'calendar'        => 'core/calendar',
			'clock'           => 'core/scheduled',
			'dismiss'         => 'core/error',
			'editor-help'     => 'core/help',
			'groups'          => 'core/people',
			'location'        => 'core/map-marker',
			'nametag'         => 'core/tag',
			'phone'           => 'core/mobile',
			'video-alt2'      => 'core/capture-video',
			'yes-alt'         => 'core/published',
		);
	}

	/**
	 * Replaces `gatherpress/icon` blocks with `core/icon` in post content.
	 *
	 * Runs across all of wp_posts with no post type restriction: icon blocks
	 * can live in any post type as well as templates, template parts,
	 * navigation, and reusable blocks. The LIKE clauses are only a coarse
	 * candidate filter; exact matching happens on the parsed blocks. Inside an
	 * RSVP block's serializedInnerBlocks attribute the block name is stored
	 * escaped, and the escaping differs by serializer (`gatherpress/icon`
	 * from the JS editor, `gatherpress\/icon` after a PHP re-serialize),
	 * so any post carrying serializedInnerBlocks is also a candidate.
	 *
	 * @return void
	 */
	private function replace_icon_blocks(): void {
		global $wpdb;

		$posts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content FROM {$wpdb->posts}
				WHERE post_content LIKE %s
				OR ( post_content LIKE %s AND post_content LIKE %s )",
				'%' . $wpdb->esc_like( 'gatherpress/icon' ) . '%',
				'%serializedInnerBlocks%',
				'%gatherpress%'
			)
		);

		foreach ( $posts as $post ) {
			$updated        = false;
			$blocks         = parse_blocks( $post->post_content );
			$updated_blocks = $this->replace_icon_blocks_recursive( $blocks, $updated );

			if ( $updated ) {
				$wpdb->update(
					$wpdb->posts,
					array( 'post_content' => serialize_blocks( $updated_blocks ) ),
					array( 'ID' => $post->ID ),
					array( '%s' ),
					array( '%d' )
				);
			}
		}
	}

	/**
	 * Replaces `gatherpress/icon` blocks with `core/icon` in block widgets.
	 *
	 * Block widgets are stored in the `widget_block` option rather than
	 * wp_posts, so they need their own pass.
	 *
	 * @return void
	 */
	private function replace_icon_blocks_in_widgets(): void {
		$widget_blocks = get_option( 'widget_block', array() );

		if ( ! is_array( $widget_blocks ) ) {
			return;
		}

		$option_updated = false;

		foreach ( $widget_blocks as $key => $widget ) {
			if (
				! is_array( $widget )
				|| empty( $widget['content'] )
				|| false === strpos( (string) $widget['content'], 'gatherpress' )
			) {
				continue;
			}

			$updated        = false;
			$blocks         = parse_blocks( $widget['content'] );
			$updated_blocks = $this->replace_icon_blocks_recursive( $blocks, $updated );

			if ( $updated ) {
				$widget_blocks[ $key ]['content'] = serialize_blocks( $updated_blocks );
				$option_updated                   = true;
			}
		}

		if ( $option_updated ) {
			update_option( 'widget_block', $widget_blocks );
		}
	}

	/**
	 * Recursively replaces `gatherpress/icon` blocks in a parsed block tree,
	 * including inside RSVP blocks' serializedInnerBlocks attribute.
	 *
	 * @param array $blocks  Array of block data.
	 * @param bool  $updated Reference to track if any updates were made.
	 * @return array Updated blocks array.
	 */
	private function replace_icon_blocks_recursive( array $blocks, bool &$updated ): array {
		foreach ( $blocks as &$block ) {
			if ( 'gatherpress/icon' === $block['blockName'] ) {
				$block = $this->transform_icon_block( $block, $updated );
			}

			// RSVP blocks store per-status inner block templates as a JSON map
			// of status => serialized block markup.
			if ( 'gatherpress/rsvp' === $block['blockName'] && ! empty( $block['attrs']['serializedInnerBlocks'] ) ) {
				$inner_blocks_data = json_decode( $block['attrs']['serializedInnerBlocks'], true );

				if ( is_array( $inner_blocks_data ) ) {
					$data_updated = false;

					foreach ( $inner_blocks_data as $status => $serialized_blocks ) {
						$status_updated       = false;
						$status_blocks        = parse_blocks( $serialized_blocks );
						$status_blocks        = $this->replace_icon_blocks_recursive( $status_blocks, $status_updated );

						if ( $status_updated ) {
							$inner_blocks_data[ $status ] = serialize_blocks( $status_blocks );
							$data_updated                 = true;
						}
					}

					if ( $data_updated ) {
						$block['attrs']['serializedInnerBlocks'] = wp_json_encode( $inner_blocks_data );
						$updated                                 = true;
					}
				}
			}

			// Recursively process inner blocks.
			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = $this->replace_icon_blocks_recursive( $block['innerBlocks'], $updated );
			}
		}

		return $blocks;
	}

	/**
	 * Transforms a single `gatherpress/icon` block into a `core/icon` block.
	 *
	 * Attribute translation:
	 * - `icon` maps through get_icon_mappings(); an absent icon means the old
	 *   block's `nametag` default. The new name is always written out because
	 *   `core/icon` has no default icon and renders nothing without one.
	 * - `iconSize` (default 24) becomes `style.dimensions.width` in px, which
	 *   the style engine applies to the rendered svg. The old block rendered a
	 *   square so width alone reproduces the size via the svg aspect ratio.
	 * - `iconColor` stored a raw color value from ColorPalette and becomes
	 *   `style.color.text` (the svg fill follows currentColor). An empty color
	 *   meant `fill: inherit`, which matches core/icon's default, so it is
	 *   dropped.
	 * - `align`, `anchor`, `className`, and `style.spacing.margin` are
	 *   supported by both blocks and carry over untouched.
	 *
	 * Icons outside the set the old block shipped are left unmigrated.
	 *
	 * @param array $block   The parsed gatherpress/icon block.
	 * @param bool  $updated Reference to track if the block was transformed.
	 * @return array The transformed block, or the original when unmappable.
	 */
	private function transform_icon_block( array $block, bool &$updated ): array {
		$mappings = $this->get_icon_mappings();
		$attrs    = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$old_icon = ! empty( $attrs['icon'] ) ? (string) $attrs['icon'] : 'nametag';

		if ( ! isset( $mappings[ $old_icon ] ) ) {
			return $block;
		}

		$style = isset( $attrs['style'] ) && is_array( $attrs['style'] ) ? $attrs['style'] : array();

		$size                         = ! empty( $attrs['iconSize'] ) ? (int) $attrs['iconSize'] : 24;
		$style['dimensions']          = isset( $style['dimensions'] ) && is_array( $style['dimensions'] ) ? $style['dimensions'] : array();
		$style['dimensions']['width'] = $size . 'px';

		if ( ! empty( $attrs['iconColor'] ) ) {
			$style['color']         = isset( $style['color'] ) && is_array( $style['color'] ) ? $style['color'] : array();
			$style['color']['text'] = (string) $attrs['iconColor'];
		}

		unset( $attrs['iconSize'], $attrs['iconColor'] );

		$attrs['icon']  = $mappings[ $old_icon ];
		$attrs['style'] = $style;

		$block['blockName'] = 'core/icon';
		$block['attrs']     = $attrs;

		$updated = true;

		return $block;
	}

	/**
	 * Migrates venue-family blocks in post content to their 0.35.0 shapes.
	 *
	 * Two rewrites share one sweep: the `gatherpress/venue-map` block moves
	 * its numeric width/height attributes to core's dimensions support
	 * (`style.dimensions` CSS strings), and the `gatherpress/venue` block
	 * drops a stored constrained inner layout now that the block defaults
	 * to flow. Runs across all of wp_posts with no post type restriction:
	 * venue blocks can live in venue posts, templates, template parts,
	 * patterns, and reusable blocks. The LIKE clauses are only a coarse
	 * candidate filter; exact matching happens on the parsed blocks. Inside
	 * an RSVP block's serializedInnerBlocks attribute the block name is
	 * stored escaped, so any post carrying serializedInnerBlocks is also a
	 * candidate.
	 *
	 * @return void
	 */
	private function migrate_venue_blocks(): void {
		global $wpdb;

		$posts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content FROM {$wpdb->posts}
				WHERE post_content LIKE %s
				OR ( post_content LIKE %s AND post_content LIKE %s )",
				'%' . $wpdb->esc_like( 'gatherpress/venue' ) . '%',
				'%serializedInnerBlocks%',
				'%gatherpress%'
			)
		);

		foreach ( $posts as $post ) {
			$updated        = false;
			$blocks         = parse_blocks( $post->post_content );
			$updated_blocks = $this->migrate_venue_blocks_recursive( $blocks, $updated );

			if ( $updated ) {
				$wpdb->update(
					$wpdb->posts,
					array( 'post_content' => serialize_blocks( $updated_blocks ) ),
					array( 'ID' => $post->ID ),
					array( '%s' ),
					array( '%d' )
				);
			}
		}
	}

	/**
	 * Migrates venue-family blocks in block widgets to their 0.35.0 shapes.
	 *
	 * Block widgets are stored in the `widget_block` option rather than
	 * wp_posts, so they need their own pass.
	 *
	 * @return void
	 */
	private function migrate_venue_blocks_in_widgets(): void {
		$widget_blocks = get_option( 'widget_block', array() );

		if ( ! is_array( $widget_blocks ) ) {
			return;
		}

		$option_updated = false;

		foreach ( $widget_blocks as $key => $widget ) {
			if (
				! is_array( $widget )
				|| empty( $widget['content'] )
				|| false === strpos( (string) $widget['content'], 'gatherpress' )
			) {
				continue;
			}

			$updated        = false;
			$blocks         = parse_blocks( $widget['content'] );
			$updated_blocks = $this->migrate_venue_blocks_recursive( $blocks, $updated );

			if ( $updated ) {
				$widget_blocks[ $key ]['content'] = serialize_blocks( $updated_blocks );
				$option_updated                   = true;
			}
		}

		if ( $option_updated ) {
			update_option( 'widget_block', $widget_blocks );
		}
	}

	/**
	 * Recursively migrates venue-family blocks in a parsed block tree,
	 * including inside RSVP blocks' serializedInnerBlocks attribute.
	 *
	 * @param array $blocks  Array of block data.
	 * @param bool  $updated Reference to track if any updates were made.
	 * @return array Updated blocks array.
	 */
	private function migrate_venue_blocks_recursive( array $blocks, bool &$updated ): array {
		foreach ( $blocks as &$block ) {
			if ( 'gatherpress/venue-map' === $block['blockName'] ) {
				$block = $this->transform_venue_map_block( $block, $updated );
			}

			if ( 'gatherpress/venue' === $block['blockName'] ) {
				$block = $this->transform_venue_layout( $block, $updated );
			}

			// RSVP blocks store per-status inner block templates as a JSON map
			// of status => serialized block markup.
			if ( 'gatherpress/rsvp' === $block['blockName'] && ! empty( $block['attrs']['serializedInnerBlocks'] ) ) {
				$inner_blocks_data = json_decode( $block['attrs']['serializedInnerBlocks'], true );

				if ( is_array( $inner_blocks_data ) ) {
					$data_updated = false;

					foreach ( $inner_blocks_data as $status => $serialized_blocks ) {
						$status_updated = false;
						$status_blocks  = parse_blocks( $serialized_blocks );
						$status_blocks  = $this->migrate_venue_blocks_recursive( $status_blocks, $status_updated );

						if ( $status_updated ) {
							$inner_blocks_data[ $status ] = serialize_blocks( $status_blocks );
							$data_updated                 = true;
						}
					}

					if ( $data_updated ) {
						$block['attrs']['serializedInnerBlocks'] = wp_json_encode( $inner_blocks_data );
						$updated                                 = true;
					}
				}
			}

			// Recursively process inner blocks.
			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = $this->migrate_venue_blocks_recursive( $block['innerBlocks'], $updated );
			}
		}

		return $blocks;
	}

	/**
	 * Moves a single venue map block's height to `style.dimensions` and
	 * drops width entirely.
	 *
	 * As of GatherPress 0.35.0 the map always fills its container — width
	 * is never stored — and height is the only stored dimension, kept as a
	 * CSS string under `style.dimensions.height`.
	 *
	 * Attribute translation:
	 * - A positive numeric `height` becomes the equivalent px string in
	 *   `style.dimensions.height` (e.g. `300` => `"300px"`). An existing
	 *   `style.dimensions.height` wins and the legacy number is dropped.
	 * - The legacy `width` attribute is removed without replacement, as is
	 *   any `style.dimensions.width` written during the 0.35.0 development
	 *   cycle — the container and the block's alignment own the width now.
	 * - A zero or invalid height meant "auto" and is dropped entirely; in
	 *   the new model an absent height means the aspect ratio (or the
	 *   Settings → Venues default height) shapes the block.
	 *
	 * Blocks carrying none of those values are left untouched.
	 *
	 * @param array $block   The parsed gatherpress/venue-map block.
	 * @param bool  $updated Reference to track if the block was transformed.
	 * @return array The transformed block.
	 */
	private function transform_venue_map_block( array $block, bool &$updated ): array {
		$attrs           = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$has_style_width = isset( $attrs['style']['dimensions']['width'] );

		if (
			! array_key_exists( 'width', $attrs )
			&& ! array_key_exists( 'height', $attrs )
			&& ! $has_style_width
		) {
			return $block;
		}

		$style               = isset( $attrs['style'] ) && is_array( $attrs['style'] ) ? $attrs['style'] : array();
		$style['dimensions'] = isset( $style['dimensions'] ) && is_array( $style['dimensions'] ) ? $style['dimensions'] : array();

		// Width is gone from the model — both the legacy attribute and any
		// dev-cycle style value.
		unset( $attrs['width'], $style['dimensions']['width'] );

		if ( array_key_exists( 'height', $attrs ) ) {
			$value = $attrs['height'];
			unset( $attrs['height'] );

			if ( is_numeric( $value ) && 0 < (int) $value && empty( $style['dimensions']['height'] ) ) {
				$style['dimensions']['height'] = (int) $value . 'px';
			}
		}

		// Don't leave an empty dimensions array (or style array) behind on a
		// block that only carried "auto" or width values.
		if ( empty( $style['dimensions'] ) ) {
			unset( $style['dimensions'] );
		}

		if ( empty( $style ) ) {
			unset( $attrs['style'] );
		} else {
			$attrs['style'] = $style;
		}

		$block['attrs'] = $attrs;

		$updated = true;

		return $block;
	}

	/**
	 * Drops a stored constrained inner layout from a venue block.
	 *
	 * As of GatherPress 0.35.0 the venue block's inner layout defaults to
	 * flow so contents track the venue's own width in every alignment. A
	 * `layout` attribute was only serialized when someone touched the
	 * layout or justification controls while the old constrained default
	 * was active — and because the frontend never applied the venue's
	 * layout classes before 0.35.0, no site ever rendered those constrained
	 * layouts. Removing them keeps existing sites rendering exactly as they
	 * always have; anyone who wants constrained content can re-enable it
	 * with the layout panel's content-width toggle, which now works on the
	 * frontend too. Layout attributes of any other type are left untouched.
	 *
	 * Only the `type` is dropped, not the whole `layout` attribute. Sibling
	 * keys (`contentSize`, `wideSize`, `justifyContent`) are values the author
	 * typed into the layout panel, and a layout without a `type` falls back to
	 * the block's flow default, so the frontend and editor still render exactly
	 * as they did before 0.35.0 while the author's own numbers survive for
	 * whoever re-enables the content-width toggle. A `layout` that held nothing
	 * but the constrained type is removed outright, as before.
	 *
	 * @param array $block   The parsed gatherpress/venue block.
	 * @param bool  $updated Reference to track if the block was transformed.
	 * @return array The transformed block.
	 */
	private function transform_venue_layout( array $block, bool &$updated ): array {
		$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();

		if (
			isset( $attrs['layout'] ) && is_array( $attrs['layout'] )
			&& 'constrained' === ( $attrs['layout']['type'] ?? '' )
		) {
			unset( $attrs['layout']['type'] );

			if ( empty( $attrs['layout'] ) ) {
				unset( $attrs['layout'] );
			}

			$block['attrs'] = $attrs;

			$updated = true;
		}

		return $block;
	}
}
