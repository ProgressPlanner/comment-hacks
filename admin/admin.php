<?php

namespace EmiliaProjects\WP\Comment\Admin;

// phpcs:ignore SlevomatCodingStandard.Namespaces.FullyQualifiedGlobalFunctions.NonFullyQualified -- Plugin Check requires defined() without backslash.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use EmiliaProjects\WP\Comment\Inc\Hacks;
use EmiliaProjects\WP\Comment\Inc\Notifications;
use WP_Comment;
use WP_Post;

/**
 * Admin handling class.
 */
class Admin {

	/**
	 * Recipient key.
	 *
	 * @var string
	 */
	private const NOTIFICATION_RECIPIENT_KEY = '_comment_notification_recipient';

	/**
	 * The plugin page hook.
	 */
	private string $hook = 'comment-experience';

	/**
	 * Holds the plugins options.
	 *
	 * @var string[]
	 */
	public array $options = [];

	/**
	 * The absolute minimum comment length when this plugin is enabled.
	 */
	private int $absolute_min = 0;

	/**
	 * Class constructor.
	 */
	public function __construct() {

		// Set the options on init, since they have translatable strings.
		\add_action( 'init', [ $this, 'set_options' ], 1, 1 );

		// Hook into init for registration of the option and the language files.
		\add_action( 'admin_init', [ $this, 'init' ] );

		// Register the settings page.
		\add_action( 'admin_menu', [ $this, 'add_config_page' ] );
		\add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );

		// Register a link to the settings page on the plugins overview page.
		\add_filter( 'plugin_action_links', [ $this, 'filter_plugin_actions' ], 10, 2 );

		// Filter the comment notification recipients.
		\add_action( 'add_meta_boxes', [ $this, 'register_meta_boxes' ] );
		\add_action( 'pre_post_update', [ $this, 'save_reroute_comment_emails' ] );

		\add_filter( 'comment_row_actions', [ $this, 'forward_to_support_action_link' ], 10, 2 );
		\add_action( 'admin_head', [ $this, 'forward_comment' ] );
		\add_filter( 'comment_text', [ $this, 'show_forward_status' ], 10, 2 );

		\add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_discussion_settings_script' ] );

		\add_action( 'wp_ajax_ch_search_users', [ $this, 'ajax_search_users' ] );

		new Comment_Parent();
	}

	/**
	 * Set the options on init, since they have translatable strings.
	 *
	 * @return void
	 */
	public function set_options() {
		$this->options = Hacks::get_options();
	}

	/**
	 * Enqueue a small script on the discussion settings page to link to the comment experience settings page.
	 *
	 * @param string $hook The current admin page.
	 *
	 * @return void
	 */
	public function enqueue_discussion_settings_script( $hook ) {
		if ( $hook !== 'options-discussion.php' ) {
			return;
		}

		\wp_add_inline_script(
			'jquery-core',
			'jQuery(document).ready(function($){
				var link = "<div style=\"margin: 15px 0;\"><strong>Note:</strong> You will find more comment settings on the <a href=\"' . \admin_url( 'options-general.php?page=' . $this->hook ) . '\">Comment Experience plugin\'s settings page</a>.</div>";
				$(".wrap > h1").after(link);
			});'
		);
	}

	/**
	 * Show when a comment was forwarded already.
	 *
	 * @param string     $comment_text Text of the current comment.
	 * @param WP_Comment $comment      The comment object. Null if not found.
	 *
	 * @return string
	 */
	public function show_forward_status( $comment_text, $comment ): string {
		if ( ! \is_admin() ) {
			return $comment_text;
		}

		$ch_forwarded = \get_comment_meta( (int) $comment->comment_ID, 'ch_forwarded', false );
		if ( $ch_forwarded ) {
			/* translators: %s is replaced by the name you're forwarding to. */
			$pre          = '<div style="background: #fff;border: 1px solid #46b450;border-left-width: 4px;box-shadow: 0 1px 1px rgba(0,0,0,.04);margin: 5px 15px 2px 0;padding: 1px 12px 1px;"><p><strong>' . \sprintf( \esc_html__( 'This comment was forwarded to %s.', 'yoast-comment-hacks' ), \esc_html( $this->options['forward_name'] ) ) . '</strong></p></div>';
			$comment_text = $pre . $comment_text;
		}

		return $comment_text;
	}

	/**
	 * Forwards a comment to an email address chosen in the settings.
	 *
	 * @return void
	 */
	public function forward_comment(): void {
		if ( empty( $this->options['forward_email'] ) ) {
			return;
		}

		if (
			isset( $_GET['ch_action'] )
			&& isset( $_GET['nonce'] )
			&& isset( $_GET['comment_id'] )
			&& $_GET['ch_action'] === 'forward_comment'
		) {
			$comment_id = (int) $_GET['comment_id'];
			if ( $comment_id <= 0 || ! \wp_verify_nonce( \sanitize_text_field( \wp_unslash( $_GET['nonce'] ) ), 'comment-hacks-forward_' . $comment_id ) ) {
				return;
			}

			$comment = \get_comment( $comment_id );
			if ( ! $comment || ! \current_user_can( 'edit_comment', $comment_id ) ) {
				return;
			}

			echo '<div class="msg updated"><p>';
			\printf(
				/* translators: %1$s is replaced by (a link to) the blog's name, %2$s by (a link to) the title of the blogpost. */
				\esc_html__( 'Forwarding comment from %1$s to %2$s.', 'yoast-comment-hacks' ),
				'<strong>' . \esc_html( $comment->comment_author ) . '</strong>',
				\esc_html( $this->options['forward_name'] )
			);
			echo '</div></div>';

			$intro = \sprintf(
				/* translators: %1$s is replaced by (a link to) the blog's name, %2$s by (a link to) the title of the post. */
				\esc_html__( 'This comment was forwarded from %1$s where it was left on: %2$s.', 'yoast-comment-hacks' ),
				'<a href=" ' . \esc_url( \get_site_url() ) . ' ">' . \esc_html( \get_bloginfo( 'name' ) ) . '</a>',
				'<a href="' . \esc_url( \get_permalink( (int) $comment->comment_post_ID ) ) . '">' . \esc_html( \get_the_title( (int) $comment->comment_post_ID ) ) . '</a>'
			) . "\n\n";

			if ( ! empty( $this->options['forward_extra'] ) ) {
				$intro .= \esc_html( $this->options['forward_extra'] ) . "\n\n";
			}

			$intro .= '---------- Forwarded message ---------
From: ' . \esc_html( $comment->comment_author ) . ' &lt;' . \esc_html( $comment->comment_author_email ) . '&gt;
Date: ' . \gmdate( 'D, M j, Y \a\t h:i A', \strtotime( $comment->comment_date ) ) . '
Subject: ' . \esc_html__( 'Comment on', 'yoast-comment-hacks' ) . ' ' . \esc_html( \get_bloginfo( 'name' ) ) . '
To: ' . \esc_html( \get_bloginfo( 'name' ) ) . ' &lt;' . \esc_html( $this->options['forward_from_email'] ) . '&gt;';
			$intro .= "\n\n";

			$content = \nl2br( $intro . \esc_html( $comment->comment_content ) );

			$headers = [
				'From: ' . \get_bloginfo( 'name' ) . ' <' . \esc_html( $this->options['forward_from_email'] ) . '>',
				'Content-Type: text/html; charset=UTF-8',
			];
			\wp_mail( $this->options['forward_email'], $this->options['forward_subject'], $content, $headers );

			// Don't send an already approved comment to the trash.
			if ( ! $comment->comment_approved ) {
				\update_comment_meta( $comment_id, 'ch_forwarded', true );
				\wp_set_comment_status( $comment_id, 'trash' );
			}
		}
	}

	/**
	 * Adds an action link to forward a comment to your support team.
	 *
	 * @param string[]   $actions The actions shown underneath comments.
	 * @param WP_Comment $comment The individual comment object.
	 *
	 * @return string[]
	 */
	public function forward_to_support_action_link( $actions, $comment ): array {
		if ( empty( $this->options['forward_email'] ) || ! \current_user_can( 'edit_comment', (int) $comment->comment_ID ) ) {
			return $actions;
		}

		// Escaped before returning the actions array.
		$label = \__( 'Forward to support', 'yoast-comment-hacks' );

		// '1' === approved, 'trash' === trashed.
		if ( $comment->comment_approved !== '1' && $comment->comment_approved !== 'trash' ) {
			// Escaped before returning the actions array.
			$label = \__( 'Forward to support & trash', 'yoast-comment-hacks' );
		}

		$actions['ch_forward'] = '<a href="' . \esc_url( \admin_url( 'edit-comments.php' ) . '?comment_id=' . $comment->comment_ID . '&ch_action=forward_comment&nonce=' . \wp_create_nonce( 'comment-hacks-forward_' . $comment->comment_ID ) ) . '">' . \esc_html( $label ) . '</a>';

		return $actions;
	}

	/**
	 * Register meta box(es).
	 *
	 * @return void
	 */
	public function register_meta_boxes(): void {
		\add_meta_box(
			'comment-hacks-reroute',
			\__( 'Comment Experience', 'yoast-comment-hacks' ),
			[
				$this,
				'meta_box_callback',
			],
			'post',
			'side'
		);
	}

	/**
	 * Meta box display callback.
	 *
	 * @param WP_Post $post Current post object.
	 *
	 * @return void
	 */
	public function meta_box_callback( $post ): void {
		$selected_id   = (int) \get_post_meta( $post->ID, self::NOTIFICATION_RECIPIENT_KEY, true );
		$selected_name = '';

		if ( $selected_id > 0 ) {
			$user = \get_userdata( $selected_id );
			if ( $user ) {
				$selected_name = $user->display_name;
			}
		}

		?>
		<input
			type="hidden"
			name="comment_notification_recipient_nonce"
			value="<?php echo \esc_attr( \wp_create_nonce( 'comment_notification_recipient_nonce' ) ); ?>"
		/>
		<label for="comment_notification_recipient_search">
			<?php \esc_html_e( 'Comment notification recipients:', 'yoast-comment-hacks' ); ?>
		</label>
		<br/>
		<input
			type="hidden"
			name="comment_notification_recipient"
			id="comment_notification_recipient"
			value="<?php echo \esc_attr( (string) $selected_id ); ?>"
		/>
		<input
			type="text"
			id="comment_notification_recipient_search"
			value="<?php echo \esc_attr( $selected_name ); ?>"
			placeholder="<?php \esc_attr_e( 'Search for a user...', 'yoast-comment-hacks' ); ?>"
			class="widefat"
			autocomplete="off"
		/>
		<ul id="comment_notification_recipient_results" style="display:none;margin:0;padding:0;list-style:none;border:1px solid #ddd;background:#fff;max-height:150px;overflow-y:auto;"></ul>
		<?php if ( $selected_id > 0 ) : ?>
		<a href="#" id="comment_notification_recipient_clear" style="display:inline;">
			<?php \esc_html_e( 'Reset to post author', 'yoast-comment-hacks' ); ?>
		</a>
		<?php else : ?>
		<a href="#" id="comment_notification_recipient_clear" style="display:none;">
			<?php \esc_html_e( 'Reset to post author', 'yoast-comment-hacks' ); ?>
		</a>
		<?php endif; ?>
		<p class="description"><?php \esc_html_e( 'Leave empty to use post author.', 'yoast-comment-hacks' ); ?></p>
		<?php
	}

	/**
	 * AJAX handler for searching users.
	 *
	 * @return void
	 */
	public function ajax_search_users(): void {
		\check_ajax_referer( 'ch_search_users_nonce', 'nonce' );

		if ( ! \current_user_can( 'edit_posts' ) ) {
			\wp_send_json_error( 'Unauthorized' );
		}

		$search = isset( $_GET['search'] ) ? \sanitize_text_field( \wp_unslash( $_GET['search'] ) ) : '';

		if ( \strlen( $search ) < 2 ) {
			\wp_send_json_success( [] );
		}

		$users = \get_users(
			[
				'search'         => '*' . $search . '*',
				'search_columns' => [ 'display_name', 'user_nicename' ],
				'role__in'       => Notifications::get_allowed_roles(),
				'number'         => 20,
				'orderby'        => 'display_name',
				'order'          => 'ASC',
			]
		);

		$results = [];
		foreach ( $users as $user ) {
			$results[] = [
				'id'   => $user->ID,
				'name' => $user->display_name,
			];
		}

		\wp_send_json_success( $results );
	}

	/**
	 * Register the options array along with the validation function.
	 *
	 * @return void
	 */
	public function init(): void {
		// Register our option array.
		\register_setting(
			Hacks::$option_name,
			Hacks::$option_name,
			[
				$this,
				'options_validate',
			]
		);
	}

	/**
	 * Enqueue our admin script.
	 *
	 * @param string $hook_suffix The current admin page.
	 *
	 * @return void
	 */
	public function enqueue( $hook_suffix ): void {
		$page = \filter_input( \INPUT_GET, 'page' );

		if ( $page === 'comment-experience' ) {
			\wp_enqueue_style(
				'emiliaprojects-comment-hacks-admin-css',
				\plugins_url( 'admin/assets/css/comment-hacks.css', \EMILIA_COMMENT_HACKS_FILE ),
				[],
				\EMILIA_COMMENT_HACKS_VERSION
			);

			\wp_enqueue_script(
				'emiliaprojects-comment-hacks-admin-js',
				\plugins_url( 'admin/assets/js/comment-hacks.js', \EMILIA_COMMENT_HACKS_FILE ),
				[],
				\EMILIA_COMMENT_HACKS_VERSION,
				true
			);
		}

		if ( $hook_suffix === 'post.php' || $hook_suffix === 'post-new.php' ) {
			\wp_enqueue_script(
				'emiliaprojects-comment-hacks-user-search',
				\plugins_url( 'admin/assets/js/user-search.js', \EMILIA_COMMENT_HACKS_FILE ),
				[ 'jquery' ],
				\EMILIA_COMMENT_HACKS_VERSION,
				true
			);

			\wp_localize_script(
				'emiliaprojects-comment-hacks-user-search',
				'chUserSearch',
				[
					'ajax_url' => \admin_url( 'admin-ajax.php' ),
					'nonce'    => \wp_create_nonce( 'ch_search_users_nonce' ),
				]
			);

			\wp_add_inline_style(
				'wp-admin',
				'#comment_notification_recipient_results li { padding: 5px; margin: 0; cursor: pointer; } #comment_notification_recipient_results li:hover { background: #f0f0f1; }'
			);
		}
	}

	/**
	 * Saves the comment email recipients post meta.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return void
	 */
	public function save_reroute_comment_emails( $post_id ): void {

		if (
			! isset( $_POST['comment_notification_recipient'], $_POST['comment_notification_recipient_nonce'] )
			|| ! \wp_verify_nonce( \sanitize_text_field( \wp_unslash( $_POST['comment_notification_recipient_nonce'] ) ), 'comment_notification_recipient_nonce' )
			|| ! \current_user_can( 'edit_post', $post_id )
		) {
			return;
		}

		$recipient_id = \filter_var( \wp_unslash( $_POST['comment_notification_recipient'] ), \FILTER_VALIDATE_INT );
		if ( $recipient_id === 0 ) {
			\delete_post_meta( $post_id, self::NOTIFICATION_RECIPIENT_KEY );
		}
		elseif ( $recipient_id > 0 && Notifications::is_allowed_recipient( $recipient_id ) ) {
			\update_post_meta( $post_id, self::NOTIFICATION_RECIPIENT_KEY, $recipient_id );
		}
	}

	/**
	 * Validate the input, make sure comment length is an integer and above the minimum value.
	 *
	 * @since 1.0
	 *
	 * @param string[] $input Input with unvalidated options.
	 *
	 * @return array<string, string|int|bool>
	 */
	public function options_validate( array $input ): array {
		$defaults = Hacks::get_defaults();

		foreach ( $input as $key => $value ) {
			switch ( $key ) {
				case 'mincomlength':
				case 'maxcomlength':
				case 'redirect_page':
				case 'comment_policy_page':
					$input[ $key ] = (int) $value;
					break;
				case 'comment_policy':
				case 'clean_emails':
				case 'disable_email_all_commenters':
				case 'allowed_com_length_note_show':
					$input[ $key ] = $this->sanitize_bool( $value );
					break;
				case 'email_subject':
				case 'email_body':
				case 'mass_email_body':
				case 'forward_name':
				case 'forward_subject':
				case 'allowed_com_length_note_text':
					$input[ $key ] = $this->sanitize_string( $value, $defaults[ $key ] );
					break;
				case 'forward_email':
				case 'forward_from_email':
					$input[ $key ] = \sanitize_email( $value );
			}
		}

		if ( ( $this->absolute_min + 1 ) > $input['mincomlength'] || empty( $input['mincomlength'] ) ) {
			\add_settings_error(
				$this->hook,
				'min_length_invalid',
				\sprintf(
					/* translators: %d is replaced with the minimum number of characters */
					\__( 'The minimum length you entered is invalid, please enter a minimum length above %d.', 'yoast-comment-hacks' ),
					$this->absolute_min
				)
			);
			$input['mincomlength'] = 15;
		}

		// The form omits unchecked boxes and the version used to detect upgrades.
		$input['version']      = \EMILIA_COMMENT_HACKS_VERSION;
		$input['clean_emails'] = $input['clean_emails'] ?? false;

		return $input + $defaults;
	}

	/**
	 * Turns checkbox values into booleans.
	 *
	 * @param string|bool $value The input value to cast to boolean.
	 *
	 * @return bool
	 */
	private function sanitize_bool( $value ): bool {
		return (bool) $value;
	}

	/**
	 * Turns empty string into defaults.
	 *
	 * @param string $value         The input value.
	 * @param string $default_value The default value of the string.
	 *
	 * @return string
	 */
	private function sanitize_string( $value, $default_value ) {
		return ( $value === '' ) ? $default_value : $value;
	}

	/**
	 * Register the config page for all users that have the manage_options capability.
	 *
	 * @return void
	 */
	public function add_config_page() {
		\add_options_page(
			\__( 'Comment Experience', 'yoast-comment-hacks' ),
			\__( 'Comment Experience', 'yoast-comment-hacks' ),
			'manage_options',
			$this->hook,
			[
				$this,
				'config_page',
			]
		);
	}

	/**
	 * Register the settings link for the plugins page.
	 *
	 * @param string[] $links The plugin action links.
	 * @param string   $file  The plugin file.
	 *
	 * @return string[]
	 */
	public function filter_plugin_actions( $links, $file ): array {
		/* Static so we don't call plugin_basename on every plugin row. */
		static $this_plugin;
		if ( ! $this_plugin ) {
			$this_plugin = \plugin_basename( \EMILIA_COMMENT_HACKS_FILE );
		}

		if ( $file === $this_plugin ) {
			$settings_link = '<a href="' . \admin_url( 'options-general.php?page=' . $this->hook ) . '">' . \__( 'Settings', 'yoast-comment-hacks' ) . '</a>';
			// Put our link before other links.
			\array_unshift( $links, $settings_link );
		}

		return $links;
	}

	/**
	 * Output the config page.
	 *
	 * @return void
	 */
	public function config_page(): void {
		require_once \EMILIA_COMMENT_HACKS_PATH . 'admin/views/config-page.php';

		// Show the content of the options array when debug is enabled.
		if ( \defined( 'WP_DEBUG' ) && \WP_DEBUG ) {
			?>
			<h4><?php \esc_html_e( 'Options debug', 'yoast-comment-hacks' ); ?></h4>
			<div style="border: 1px solid #aaa; padding: 20px;">
				<?php
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Debug output.
				echo \str_replace(
					'<code>',
					'<code style="background-color: #eee; margin: 0; padding: 0;">',
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- This is only shown in debug mode.
					\highlight_string( "<?php\n\$this->options = " . \var_export( $this->options, true ) . ';', true )
				);
				?>
			</div>
			<?php
		}
	}
}
