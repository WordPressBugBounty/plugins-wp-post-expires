<?php
/**
 * Notification templates.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Notification;

use WPPostExpires\Domain\ActionType;
use WPPostExpires\Domain\Expiration;

/**
 * Builds the subject, the plain text body and the HTML body of the two
 * notification e-mails: the expiration report and the advance notice.
 *
 * Every template understands the same six placeholders:
 * `{post_title}`, `{post_url}`, `{edit_url}`, `{expire_date}`, `{action}`
 * and `{site_name}`.
 */
final class Templates {

	/**
	 * E-mail sent once an expiration has run successfully.
	 */
	const TYPE_EXPIRED = 'expired';

	/**
	 * E-mail sent some days before the expiration date.
	 */
	const TYPE_NOTICE = 'notice';

	/**
	 * Placeholder names understood by the templates.
	 */
	const PLACEHOLDERS = array(
		'post_title',
		'post_url',
		'edit_url',
		'expire_date',
		'action',
		'site_name',
	);

	/**
	 * Build the placeholder values for a post.
	 *
	 * @param int             $post_id    Post ID.
	 * @param Expiration|null $expiration Expiration, when known.
	 * @return array<string, string>
	 */
	public function variables( int $post_id, ?Expiration $expiration = null ): array {
		$post  = get_post( $post_id );
		$title = ( $post instanceof \WP_Post ) ? (string) $post->post_title : '';

		if ( '' === $title ) {
			/* translators: %d: post ID. */
			$title = sprintf( __( '(no title) #%d', 'wp-post-expires' ), $post_id );
		}

		$timestamp = ( null !== $expiration ) ? $expiration->timestamp() : null;
		$action    = ( null !== $expiration ) ? $expiration->action() : '';

		return array(
			'post_title'  => $title,
			'post_url'    => (string) get_permalink( $post_id ),
			'edit_url'    => (string) get_edit_post_link( $post_id, 'raw' ),
			'expire_date' => $this->formatDate( $timestamp ),
			'action'      => $this->actionLabel( $action ),
			'site_name'   => $this->siteName(),
		);
	}

	/**
	 * Default subject line for a notification type.
	 *
	 * @param string                $type Notification type.
	 * @param array<string, string> $vars Placeholder values.
	 * @return string
	 */
	public function subject( string $type, array $vars ): string {
		if ( self::TYPE_NOTICE === $type ) {
			/* translators: 1: site name, 2: post title. */
			$template = __( '[%1$s] "%2$s" expires soon', 'wp-post-expires' );
		} else {
			/* translators: 1: site name, 2: post title. */
			$template = __( '[%1$s] "%2$s" has expired', 'wp-post-expires' );
		}

		$subject = sprintf(
			$template,
			isset( $vars['site_name'] ) ? $vars['site_name'] : '',
			isset( $vars['post_title'] ) ? $vars['post_title'] : ''
		);

		return $this->sanitiseHeader( $subject );
	}

	/**
	 * Plain text body.
	 *
	 * @param string                $type Notification type.
	 * @param array<string, string> $vars Placeholder values.
	 * @return string
	 */
	public function text( string $type, array $vars ): string {
		$template = $this->template( $type, 'text' );

		return $this->replace( $template, $vars, false );
	}

	/**
	 * HTML body, wrapped in a minimal, self contained document.
	 *
	 * No remote asset is ever referenced.
	 *
	 * @param string                $type Notification type.
	 * @param array<string, string> $vars Placeholder values.
	 * @return string
	 */
	public function html( string $type, array $vars ): string {
		$body = $this->replace( $this->template( $type, 'html' ), $vars, true );

		$document  = '<!DOCTYPE html><html><head><meta charset="utf-8">';
		$document .= '<title>' . esc_html( $this->subject( $type, $vars ) ) . '</title></head>';
		$document .= '<body style="margin:0;padding:24px;background:#f6f7f7;';
		$document .= 'font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;';
		$document .= 'font-size:14px;line-height:1.6;color:#1d2327;">';
		$document .= '<div style="max-width:600px;margin:0 auto;background:#ffffff;';
		$document .= 'border:1px solid #dcdcde;border-radius:4px;padding:24px;">';
		$document .= $body;
		$document .= '</div></body></html>';

		return $document;
	}

	/**
	 * The raw template for a type and a format.
	 *
	 * @param string $type   Notification type.
	 * @param string $format Either `text` or `html`.
	 * @return string
	 */
	public function template( string $type, string $format ): string {
		$template = ( 'html' === $format )
			? $this->defaultHtmlTemplate( $type )
			: $this->defaultTextTemplate( $type );

		/**
		 * Filters a notification template before placeholders are replaced.
		 *
		 * @param string $template Raw template.
		 * @param string $type     Notification type, `expired` or `notice`.
		 * @param string $format   Either `text` or `html`.
		 */
		$filtered = apply_filters( 'wppe_notification_template', $template, $type, $format );

		return is_string( $filtered ) ? $filtered : $template;
	}

	/**
	 * Replace the placeholders in a template.
	 *
	 * @param string                $template Raw template.
	 * @param array<string, string> $vars     Placeholder values.
	 * @param bool                  $escape   Whether the output goes into HTML.
	 * @return string
	 */
	private function replace( string $template, array $vars, bool $escape ): string {
		$search  = array();
		$replace = array();

		foreach ( self::PLACEHOLDERS as $name ) {
			$value = isset( $vars[ $name ] ) ? (string) $vars[ $name ] : '';

			if ( $escape ) {
				$value = in_array( $name, array( 'post_url', 'edit_url' ), true )
					? esc_url( $value )
					: esc_html( $value );
			}

			$search[]  = '{' . $name . '}';
			$replace[] = $value;
		}

		return str_replace( $search, $replace, $template );
	}

	/**
	 * Default plain text template.
	 *
	 * @param string $type Notification type.
	 * @return string
	 */
	private function defaultTextTemplate( string $type ): string {
		if ( self::TYPE_NOTICE === $type ) {
			return implode(
				"\n",
				array(
					__( 'Hello,', 'wp-post-expires' ),
					'',
					__( 'The following content is about to expire on {site_name}:', 'wp-post-expires' ),
					'',
					__( 'Title: {post_title}', 'wp-post-expires' ),
					__( 'Expires on: {expire_date}', 'wp-post-expires' ),
					__( 'Action to be applied: {action}', 'wp-post-expires' ),
					'',
					__( 'View: {post_url}', 'wp-post-expires' ),
					__( 'Edit: {edit_url}', 'wp-post-expires' ),
					'',
					__( 'If this date is wrong, change it or remove it from the edit screen.', 'wp-post-expires' ),
					'',
					__( 'This message was sent automatically by WP Post Expires.', 'wp-post-expires' ),
				)
			);
		}

		return implode(
			"\n",
			array(
				__( 'Hello,', 'wp-post-expires' ),
				'',
				__( 'The following content has expired on {site_name}:', 'wp-post-expires' ),
				'',
				__( 'Title: {post_title}', 'wp-post-expires' ),
				__( 'Expired on: {expire_date}', 'wp-post-expires' ),
				__( 'Action applied: {action}', 'wp-post-expires' ),
				'',
				__( 'View: {post_url}', 'wp-post-expires' ),
				__( 'Edit: {edit_url}', 'wp-post-expires' ),
				'',
				__( 'This message was sent automatically by WP Post Expires.', 'wp-post-expires' ),
			)
		);
	}

	/**
	 * Default HTML template body.
	 *
	 * @param string $type Notification type.
	 * @return string
	 */
	private function defaultHtmlTemplate( string $type ): string {
		$is_notice = ( self::TYPE_NOTICE === $type );

		$intro = $is_notice
			? __( 'The following content is about to expire on <strong>{site_name}</strong>:', 'wp-post-expires' )
			: __( 'The following content has expired on <strong>{site_name}</strong>:', 'wp-post-expires' );

		$date_label = $is_notice
			? __( 'Expires on', 'wp-post-expires' )
			: __( 'Expired on', 'wp-post-expires' );

		$action_label = $is_notice
			? __( 'Action to be applied', 'wp-post-expires' )
			: __( 'Action applied', 'wp-post-expires' );

		$row = '<tr><th align="left" style="padding:6px 12px 6px 0;font-weight:600;white-space:nowrap;">%1$s</th>'
			. '<td style="padding:6px 0;">%2$s</td></tr>';

		$html  = '<p style="margin:0 0 16px;">' . esc_html__( 'Hello,', 'wp-post-expires' ) . '</p>';
		$html .= '<p style="margin:0 0 16px;">' . $intro . '</p>';
		$html .= '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 16px;font-size:14px;">';
		$html .= sprintf( $row, esc_html__( 'Title', 'wp-post-expires' ), '{post_title}' );
		$html .= sprintf( $row, esc_html( $date_label ), '{expire_date}' );
		$html .= sprintf( $row, esc_html( $action_label ), '{action}' );
		$html .= '</table>';
		$html .= '<p style="margin:0 0 16px;">';
		$html .= '<a href="{post_url}" style="display:inline-block;padding:8px 16px;margin-right:8px;';
		$html .= 'background:#2271b1;color:#ffffff;text-decoration:none;border-radius:3px;">';
		$html .= esc_html__( 'View content', 'wp-post-expires' ) . '</a>';
		$html .= '<a href="{edit_url}" style="display:inline-block;padding:8px 16px;';
		$html .= 'border:1px solid #2271b1;color:#2271b1;text-decoration:none;border-radius:3px;">';
		$html .= esc_html__( 'Edit content', 'wp-post-expires' ) . '</a>';
		$html .= '</p>';

		if ( $is_notice ) {
			$html .= '<p style="margin:0 0 16px;">';
			$html .= esc_html__( 'If this date is wrong, change it or remove it from the edit screen.', 'wp-post-expires' );
			$html .= '</p>';
		}

		$html .= '<p style="margin:0;color:#646970;font-size:12px;">';
		$html .= esc_html__( 'This message was sent automatically by WP Post Expires.', 'wp-post-expires' );
		$html .= '</p>';

		return $html;
	}

	/**
	 * Human label of an action slug.
	 *
	 * @param string $slug Action slug.
	 * @return string
	 */
	private function actionLabel( string $slug ): string {
		if ( '' === $slug ) {
			return __( 'None', 'wp-post-expires' );
		}

		$all = ActionType::all();

		return isset( $all[ $slug ] ) ? (string) $all[ $slug ] : $slug;
	}

	/**
	 * Format a UTC timestamp for display in an e-mail.
	 *
	 * @param int|null $timestamp UTC timestamp.
	 * @return string
	 */
	private function formatDate( ?int $timestamp ): string {
		if ( null === $timestamp ) {
			return __( 'never', 'wp-post-expires' );
		}

		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

		return (string) wp_date( (string) $format, $timestamp );
	}

	/**
	 * Decoded site name.
	 *
	 * @return string
	 */
	private function siteName(): string {
		return wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * Strip anything that could break an e-mail header.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private function sanitiseHeader( string $value ): string {
		return trim( (string) preg_replace( '/[\r\n\t]+/', ' ', $value ) );
	}
}
