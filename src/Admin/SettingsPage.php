<?php
/**
 * Settings screen.
 *
 * @package LinkKeeper
 */

namespace LinkKeeper\Admin;

use LinkKeeper\Plugin;
use LinkKeeper\Settings\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Settings API page. Only the options a site owner needs are shown;
 * the rest keep their defaults.
 */
final class SettingsPage {

	public const GROUP = 'lkeeper_settings_group';

	/**
	 * Keys edited on this page that are checkboxes.
	 */
	private const CHECKBOXES = array( 'scan_comments', 'check_images', 'check_iframes', 'browser_user_agent', 'keep_data_on_uninstall', 'email_digest', 'gentle_mode' );

	/**
	 * Keys the form may change. Other keys (pause state, internal limits) are kept.
	 */
	private const FORM_KEYS = array( 'post_types', 'scan_comments', 'check_images', 'check_iframes', 'exclusions', 'failure_attempts', 'recheck_hours', 'interval_ok_days', 'request_timeout', 'check_batch_size', 'self_requests', 'gentle_mode', 'browser_user_agent', 'keep_data_on_uninstall', 'audit_checks', 'email_digest', 'email_to', 'email_day' );

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Registers the setting.
	 */
	public function register(): void {
		register_setting(
			self::GROUP,
			Options::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'show_in_rest'      => false,
			)
		);
		add_filter( 'option_page_capability_' . self::GROUP, array( Admin::class, 'capability' ) );
	}

	/**
	 * Merges submitted values over the stored ones and sanitizes them.
	 *
	 * The callback also runs for update_option() calls made by the plugin itself
	 * (for example pause/resume); those pass a full array and are kept as is.
	 * A form submission is marked with "_form" and may change only FORM_KEYS.
	 *
	 * @param mixed $input Submitted values.
	 * @return array<string, mixed>
	 */
	public function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		if ( isset( $input['_form'] ) ) {
			$input = array_intersect_key( $input, array_flip( self::FORM_KEYS ) );
		}
		foreach ( self::CHECKBOXES as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$input[ $key ] = '1' === (string) $input[ $key ];
			}
		}
		if ( isset( $input['post_types'] ) ) {
			$allowed             = array_keys( self::post_types() );
			$input['post_types'] = array_values( array_intersect( array_map( 'sanitize_key', (array) $input['post_types'] ), $allowed ) );
		}
		if ( isset( $input['audit_checks'] ) ) {
			$input['audit_checks'] = array_values( array_filter( array_map( 'sanitize_key', (array) $input['audit_checks'] ) ) );
		}
		if ( isset( $input['exclusions'] ) && is_string( $input['exclusions'] ) ) {
			$input['exclusions'] = preg_split( '/[\r\n]+/', $input['exclusions'] );
		}
		return Options::sanitize( array_merge( $this->plugin->options->all(), $input ) );
	}

	/**
	 * Post types that can be scanned.
	 *
	 * @return array<string, string> name => label
	 */
	public static function post_types(): array {
		$types = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( 'attachment' === $type->name ) {
				continue;
			}
			$types[ $type->name ] = (string) $type->labels->name;
		}
		return $types;
	}

	/**
	 * Page output.
	 */
	public function render(): void {
		if ( ! current_user_can( Admin::capability() ) ) {
			return;
		}
		$o    = $this->plugin->options->all();
		$name = Options::OPTION;

		echo '<div class="wrap lkeeper">';
		echo '<h1>' . esc_html__( 'Link Keeper settings', 'link-keeper' ) . '</h1>';
		settings_errors();
		echo '<form method="post" action="options.php">';
		settings_fields( self::GROUP );
		printf( '<input type="hidden" name="%s[_form]" value="1" />', esc_attr( $name ) );

		echo '<h2>' . esc_html__( 'What to scan', 'link-keeper' ) . '</h2><table class="form-table" role="presentation">';

		echo '<tr><th scope="row">' . esc_html__( 'Post types', 'link-keeper' ) . '</th><td><fieldset>';
		printf( '<input type="hidden" name="%s[post_types][]" value="" />', esc_attr( $name ) );
		foreach ( self::post_types() as $type => $label ) {
			printf(
				'<label><input type="checkbox" name="%1$s[post_types][]" value="%2$s"%3$s /> %4$s</label><br />',
				esc_attr( $name ),
				esc_attr( $type ),
				checked( in_array( $type, (array) $o['post_types'], true ), true, false ),
				esc_html( $label )
			);
		}
		echo '<p class="description">' . esc_html__( 'Only published content is scanned. Changing this starts a rescan in the background.', 'link-keeper' ) . '</p>';
		echo '</fieldset></td></tr>';

		$this->checkbox_row( 'scan_comments', __( 'Comments', 'link-keeper' ), __( 'Scan links in approved comments', 'link-keeper' ), $o );
		$this->checkbox_row( 'check_images', __( 'Images', 'link-keeper' ), __( 'Check image URLs', 'link-keeper' ), $o );
		$this->checkbox_row( 'check_iframes', __( 'Embeds', 'link-keeper' ), __( 'Check iframes and embedded videos', 'link-keeper' ), $o );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Checking', 'link-keeper' ) . '</h2><table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="lkeeper-exclusions">' . esc_html__( 'Do not check', 'link-keeper' ) . '</label></th><td>';
		printf(
			'<textarea id="lkeeper-exclusions" class="large-text code" rows="5" name="%1$s[exclusions]">%2$s</textarea>',
			esc_attr( $name ),
			esc_textarea( implode( "\n", (array) $o['exclusions'] ) )
		);
		echo '<p class="description">' . esc_html__( 'One rule per line: a domain (example.com, includes subdomains) or a URL pattern with * (example.com/private/*).', 'link-keeper' ) . '</p></td></tr>';

		$this->number_row( 'failure_attempts', __( 'Failed checks before “broken”', 'link-keeper' ), 2, 5, '', $o );
		$this->number_row( 'recheck_hours', __( 'Hours between repeat checks', 'link-keeper' ), 1, 168, __( 'A link that fails is checked again after this time before it is reported.', 'link-keeper' ), $o );
		$this->number_row( 'interval_ok_days', __( 'Recheck working links every (days)', 'link-keeper' ), 1, 365, '', $o );
		$this->number_row( 'request_timeout', __( 'Request timeout (seconds)', 'link-keeper' ), 3, 60, '', $o );
		$this->number_row( 'check_batch_size', __( 'External links per run', 'link-keeper' ), 1, 100, __( 'A run starts every 5 minutes, more often while there is a backlog. Lower it on slow hosting.', 'link-keeper' ), $o );
		$this->number_row( 'self_requests', __( 'Requests to your own site per run', 'link-keeper' ), 0, 10, __( 'Posts, uploads and home pages are checked without requests. Other internal links (archives and the like) need a request that builds a full page on your server.', 'link-keeper' ), $o );
		$this->checkbox_row(
			'gentle_mode',
			__( 'Gentle mode', 'link-keeper' ),
			__( 'Go easy on weak shared hosting', 'link-keeper' ),
			$o,
			sprintf(
				/* translators: 1: posts, 2: external links, 3: seconds, 4: requests to the own site. */
				__( 'At most %1$d posts, %2$d external links, %3$d seconds and %4$d request to your own site per run, and only one run every 5 minutes. Use it if your hosting reports exhausted resources.', 'link-keeper' ),
				Options::GENTLE_INDEX_BATCH,
				Options::GENTLE_CHECK_BATCH,
				Options::GENTLE_TIME_BUDGET,
				Options::GENTLE_SELF_REQUESTS
			)
		);
		$this->checkbox_row( 'browser_user_agent', __( 'User-Agent', 'link-keeper' ), __( 'Identify as a regular browser for all requests (by default only failed links are retried this way)', 'link-keeper' ), $o );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Content audit', 'link-keeper' ) . '</h2><table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html__( 'Checks', 'link-keeper' ) . '</th><td><fieldset>';
		printf( '<input type="hidden" name="%s[audit_checks][]" value="" />', esc_attr( $name ) );
		foreach ( array( 'alt_missing', 'no_thumbnail', 'no_meta_description', 'orphan' ) as $check ) {
			printf(
				'<label><input type="checkbox" name="%1$s[audit_checks][]" value="%2$s"%3$s /> %4$s</label><br />',
				esc_attr( $name ),
				esc_attr( $check ),
				checked( in_array( $check, (array) $o['audit_checks'], true ), true, false ),
				esc_html( Labels::audit_check( $check ) )
			);
		}
		echo '<p class="description">' . esc_html__( 'Meta descriptions are read from Yoast SEO, Rank Math, SEOPress or All in One SEO when one of them is active.', 'link-keeper' ) . '</p>';
		echo '</fieldset></td></tr></table>';

		echo '<h2>' . esc_html__( 'Weekly email', 'link-keeper' ) . '</h2><table class="form-table" role="presentation">';
		$this->checkbox_row( 'email_digest', __( 'Summary', 'link-keeper' ), __( 'Send a weekly summary of broken links and audit issues', 'link-keeper' ), $o );
		echo '<tr><th scope="row"><label for="lkeeper-email-to">' . esc_html__( 'Send to', 'link-keeper' ) . '</label></th><td>';
		printf(
			'<input type="email" class="regular-text" id="lkeeper-email-to" name="%1$s[email_to]" value="%2$s" placeholder="%3$s" />',
			esc_attr( $name ),
			esc_attr( (string) $o['email_to'] ),
			esc_attr( (string) get_option( 'admin_email' ) )
		);
		echo '<p class="description">' . esc_html__( 'Empty: the site administrator email. The email is sent by your own site with wp_mail().', 'link-keeper' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="lkeeper-email-day">' . esc_html__( 'Day of the week', 'link-keeper' ) . '</label></th><td>';
		printf( '<select id="lkeeper-email-day" name="%s[email_day]">', esc_attr( $name ) );
		global $wp_locale;
		for ( $day = 0; $day < 7; $day++ ) {
			printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $day, selected( (int) $o['email_day'], $day, false ), esc_html( $wp_locale->get_weekday( $day ) ) );
		}
		echo '</select></td></tr></table>';

		echo '<h2>' . esc_html__( 'Data', 'link-keeper' ) . '</h2><table class="form-table" role="presentation">';
		$this->checkbox_row( 'keep_data_on_uninstall', __( 'Uninstall', 'link-keeper' ), __( 'Keep the link data and settings when the plugin is deleted', 'link-keeper' ), $o );
		echo '</table>';

		submit_button();
		echo '</form></div>';
	}

	/**
	 * Checkbox row (with a hidden "0" so that unchecking is saved).
	 *
	 * @param string               $key   Setting.
	 * @param string               $title Row title.
	 * @param string               $label Checkbox label.
	 * @param array<string, mixed> $o     Settings.
	 * @param string               $help  Help text under the checkbox.
	 */
	private function checkbox_row( string $key, string $title, string $label, array $o, string $help = '' ): void {
		$field = Options::OPTION . '[' . $key . ']';
		printf(
			'<tr><th scope="row">%1$s</th><td><input type="hidden" name="%2$s" value="0" /><label><input type="checkbox" name="%2$s" value="1"%3$s /> %4$s</label>%5$s</td></tr>',
			esc_html( $title ),
			esc_attr( $field ),
			checked( ! empty( $o[ $key ] ), true, false ),
			esc_html( $label ),
			'' === $help ? '' : '<p class="description">' . esc_html( $help ) . '</p>'
		);
	}

	/**
	 * Number row.
	 *
	 * @param string               $key         Setting.
	 * @param string               $title       Label.
	 * @param int                  $min         Min.
	 * @param int                  $max         Max.
	 * @param string               $description Help text.
	 * @param array<string, mixed> $o           Settings.
	 */
	private function number_row( string $key, string $title, int $min, int $max, string $description, array $o ): void {
		$id = 'lkeeper-' . str_replace( '_', '-', $key );
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input type="number" class="small-text" id="%1$s" name="%3$s" value="%4$d" min="%5$d" max="%6$d" />',
			esc_attr( $id ),
			esc_html( $title ),
			esc_attr( Options::OPTION . '[' . $key . ']' ),
			(int) $o[ $key ],
			(int) $min,
			(int) $max
		);
		if ( '' !== $description ) {
			echo '<p class="description">' . esc_html( $description ) . '</p>';
		}
		echo '</td></tr>';
	}
}
