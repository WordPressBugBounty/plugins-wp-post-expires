<?php
/**
 * Notification mailer.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Notification;

use WPPostExpires\Domain\Expiration;
use WPPostExpires\Domain\Result;
use WPPostExpires\Repository\ExpirationRepository;
use WPPostExpires\Settings;

/**
 * Sends the two notification e-mails.
 *
 * The expiration e-mail is hooked on `wppe_after_expire` and only goes out
 * when the action reported success, which also means the runner has already
 * written the log row. Nothing is ever sent for a skipped or failed run.
 */
final class Mailer {

	/**
	 * Plugin settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Template builder.
	 *
	 * @var Templates
	 */
	private $templates;

	/**
	 * Expiration repository.
	 *
	 * @var ExpirationRepository
	 */
	private $repository;

	/**
	 * Constructor.
	 *
	 * @param Settings             $settings   Plugin settings.
	 * @param Templates            $templates  Template builder.
	 * @param ExpirationRepository $repository Expiration repository.
	 */
	public function __construct( Settings $settings, Templates $templates, ExpirationRepository $repository ) {
		$this->settings   = $settings;
		$this->templates  = $templates;
		$this->repository = $repository;
	}

	/**
	 * Message data captured before a permanent deletion.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private $snapshots = array();

	/**
	 * Keep what the e-mail needs before the content is permanently deleted.
	 *
	 * @param int             $post_id    Post ID.
	 * @param Expiration|null $expiration Expiration about to run.
	 * @return void
	 */
	public function snapshot( $post_id, $expiration = null ): void {
		$post_id = (int) $post_id;

		if ( ! $this->isEnabled() || ! $expiration instanceof Expiration || 'delete' !== $expiration->action() ) {
			return;
		}

		$vars = $this->templates->variables( $post_id, $expiration );

		// The content pages are about to disappear: link to the log instead.
		$vars['post_url'] = admin_url( 'admin.php?page=wppe-log' );
		$vars['edit_url'] = $vars['post_url'];

		$this->snapshots[ $post_id ] = array(
			'recipients' => $this->recipients( $post_id ),
			'vars'       => $vars,
		);
	}

	/**
	 * Register the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wppe_before_expire', array( $this, 'snapshot' ), 20, 2 );
		add_action( 'wppe_after_expire', array( $this, 'onAfterExpire' ), 20, 2 );
	}

	/**
	 * Send the expiration e-mail once an action succeeded and was logged.
	 *
	 * @param int    $post_id Post ID.
	 * @param Result $result  Run result.
	 * @return void
	 */
	public function onAfterExpire( $post_id, $result = null ): void {
		$post_id = (int) $post_id;

		if ( $post_id <= 0 || ! $result instanceof Result || ! $result->isSuccess() ) {
			return;
		}

		$this->sendExpired( $post_id );
	}

	/**
	 * Send the "content has expired" e-mail.
	 *
	 * @param int             $post_id    Post ID.
	 * @param Expiration|null $expiration Expiration, resolved from storage when null.
	 * @return bool Whether wp_mail() accepted the message.
	 */
	public function sendExpired( int $post_id, ?Expiration $expiration = null ): bool {
		return $this->send( Templates::TYPE_EXPIRED, $post_id, $expiration );
	}

	/**
	 * Send the advance notice e-mail.
	 *
	 * @param int             $post_id    Post ID.
	 * @param Expiration|null $expiration Expiration, resolved from storage when null.
	 * @return bool Whether wp_mail() accepted the message.
	 */
	public function sendNotice( int $post_id, ?Expiration $expiration = null ): bool {
		return $this->send( Templates::TYPE_NOTICE, $post_id, $expiration );
	}

	/**
	 * Whether notifications are enabled at all.
	 *
	 * @return bool
	 */
	public function isEnabled(): bool {
		return (bool) $this->settings->get( 'notify_enabled', false );
	}

	/**
	 * Resolve the recipients of a notification.
	 *
	 * Depending on the `notify_roles` setting the list is built from the post
	 * author, from the site administrator and from the free form addresses in
	 * `notify_emails`. The result is always filtered through
	 * `wppe_notification_recipients`.
	 *
	 * @param int $post_id Post ID.
	 * @return string[] Unique, valid e-mail addresses.
	 */
	public function recipients( int $post_id ): array {
		$roles = $this->settings->get( 'notify_roles', array( 'author' ) );
		$roles = is_array( $roles ) ? $roles : array( 'author' );

		$emails = array();

		if ( in_array( 'author', $roles, true ) ) {
			$post = get_post( $post_id );

			if ( $post instanceof \WP_Post ) {
				$author = get_userdata( (int) $post->post_author );

				if ( $author && is_string( $author->user_email ) ) {
					$emails[] = $author->user_email;
				}
			}
		}

		if ( in_array( 'admin', $roles, true ) ) {
			$emails[] = (string) get_option( 'admin_email' );
		}

		if ( in_array( 'custom', $roles, true ) ) {
			$custom = $this->settings->get( 'notify_emails', array() );

			if ( is_string( $custom ) ) {
				$split  = preg_split( '/[,;\s]+/', $custom );
				$custom = false === $split ? array() : $split;
			}

			if ( is_array( $custom ) ) {
				foreach ( $custom as $email ) {
					if ( is_scalar( $email ) ) {
						$emails[] = (string) $email;
					}
				}
			}
		}

		/**
		 * Filters the recipients of a WP Post Expires notification.
		 *
		 * @param string[] $emails  Candidate addresses.
		 * @param int      $post_id Post ID.
		 */
		$emails = apply_filters( 'wppe_notification_recipients', $emails, $post_id );
		$emails = is_array( $emails ) ? $emails : array();

		$valid = array();

		foreach ( $emails as $email ) {
			if ( ! is_scalar( $email ) ) {
				continue;
			}

			$email = trim( (string) $email );

			if ( '' !== $email && is_email( $email ) ) {
				$valid[ strtolower( $email ) ] = $email;
			}
		}

		return array_values( $valid );
	}

	/**
	 * Build and send a notification.
	 *
	 * @param string          $type       Notification type.
	 * @param int             $post_id    Post ID.
	 * @param Expiration|null $expiration Expiration, resolved from storage when null.
	 * @return bool
	 */
	private function send( string $type, int $post_id, ?Expiration $expiration = null ): bool {
		if ( ! $this->isEnabled() || $post_id <= 0 ) {
			return false;
		}

		$exists   = get_post( $post_id ) instanceof \WP_Post;
		$snapshot = $this->snapshots[ $post_id ] ?? null;

		if ( ! $exists && null === $snapshot ) {
			return false;
		}

		$recipients = $exists ? $this->recipients( $post_id ) : $snapshot['recipients'];

		if ( empty( $recipients ) ) {
			return false;
		}

		if ( $exists && null === $expiration ) {
			$expiration = $this->resolveExpiration( $post_id );
		}

		$vars    = $exists ? $this->templates->variables( $post_id, $expiration ) : $snapshot['vars'];
		$subject = $this->templates->subject( $type, $vars );

		/**
		 * Filters the subject of a WP Post Expires notification.
		 *
		 * @param string $subject Subject line.
		 * @param int    $post_id Post ID.
		 */
		$subject = (string) apply_filters( 'wppe_notification_subject', $subject, $post_id );
		$subject = trim( (string) preg_replace( '/[\r\n\t]+/', ' ', $subject ) );

		$html = $this->templates->html( $type, $vars );
		$text = $this->templates->text( $type, $vars );

		$headers = array(
			'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ),
		);

		/**
		 * Filters the headers of a WP Post Expires notification.
		 *
		 * @param string[] $headers Mail headers.
		 * @param int      $post_id Post ID.
		 * @param string   $type    Notification type.
		 */
		$headers = apply_filters( 'wppe_notification_headers', $headers, $post_id, $type );
		$headers = is_array( $headers ) ? $headers : array();

		$original = array(
			array(
				'to'   => $recipients,
				'html' => $html,
				'text' => $text,
			),
		);

		/**
		 * Filters the messages of a WP Post Expires notification, so that one
		 * group of recipients can receive a different body than another.
		 *
		 * @param array<int,array{to:string[],html:string,text:string}> $messages Messages to send.
		 * @param int                                                   $post_id  Post ID.
		 * @param string                                                $type     Notification type.
		 */
		$messages = apply_filters( 'wppe_notification_messages', $original, $post_id, $type );
		$messages = is_array( $messages ) && array() !== $messages ? $messages : $original;
		$sent     = false;

		foreach ( $messages as $message ) {
			$text = (string) $message['text'];

			// wp_mail() has no multipart API, so the plain text body is carried as
			// the alternative part through PHPMailer for the duration of this send.
			$alt_body = static function ( $phpmailer ) use ( $text ) {
				if ( is_object( $phpmailer ) && property_exists( $phpmailer, 'AltBody' ) ) {
					$phpmailer->AltBody = $text; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.NotSnakeCaseMemberVar
				}
			};

			add_action( 'phpmailer_init', $alt_body, 99 );

			// One accepted message is enough: a retry would duplicate the others.
			$sent = wp_mail( $message['to'], $subject, (string) $message['html'], $headers ) || $sent;

			remove_action( 'phpmailer_init', $alt_body, 99 );
		}

		/**
		 * Fires after a notification has been handed over to wp_mail().
		 *
		 * @param int      $post_id    Post ID.
		 * @param string   $type       Notification type.
		 * @param bool     $sent       Whether wp_mail() accepted the message.
		 * @param string[] $recipients Recipients.
		 */
		do_action( 'wppe_notification_sent', $post_id, $type, (bool) $sent, $recipients );

		return (bool) $sent;
	}

	/**
	 * Resolve the expiration of a post, falling back to what the run stored.
	 *
	 * After a successful run the repository may have cleared the schedule, so
	 * the `_wppe_expired_at` and `_wppe_action` meta are used as a fallback to
	 * keep the e-mail accurate.
	 *
	 * @param int $post_id Post ID.
	 * @return Expiration
	 */
	private function resolveExpiration( int $post_id ): Expiration {
		$expiration = $this->repository->find( $post_id );

		if ( $expiration->hasDate() ) {
			return $expiration;
		}

		$expired_at = get_post_meta( $post_id, '_wppe_expired_at', true );
		$action     = get_post_meta( $post_id, '_wppe_action', true );
		$args       = get_post_meta( $post_id, '_wppe_action_args', true );

		if ( ! is_numeric( $expired_at ) || (int) $expired_at <= 0 ) {
			return $expiration;
		}

		return new Expiration(
			$post_id,
			(int) $expired_at,
			is_string( $action ) ? $action : '',
			is_array( $args ) ? $args : array()
		);
	}
}
