<?php
/**
 * Form field rendering for admin screens.
 *
 * @package ShivBodh\Mail\Admin
 */

namespace ShivBodh\Mail\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Secrets are never printed: a saved secret shows as "saved" with an option to
 * replace or remove it. Values from wp-config.php constants are read-only.
 */
final class Fields {

	/**
	 * Render one field row.
	 *
	 * @param string $name     Input name.
	 * @param string $id       Input id.
	 * @param array  $field    Field schema.
	 * @param mixed  $value    Current value (never a secret).
	 * @param array  $state    has_secret, external (constant name), clear_name.
	 */
	public static function row( $name, $id, array $field, $value, array $state = array() ) {
		$type     = isset( $field['type'] ) ? $field['type'] : 'text';
		$label    = isset( $field['label'] ) ? $field['label'] : $name;
		$help     = isset( $field['help'] ) ? $field['help'] : '';
		$external = isset( $state['external'] ) ? (string) $state['external'] : '';

		echo '<div class="sbm-field sbm-field-' . esc_attr( $type ) . '">';

		if ( 'checkbox' === $type ) {
			echo '<label class="sbm-check" for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1" ' . checked( (bool) $value, true, false ) . ( '' !== $external ? ' disabled' : '' ) . '> <span>' . esc_html( $label ) . '</span></label>';
		} else {
			echo '<label class="sbm-label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . ( ! empty( $field['required'] ) ? ' <span class="sbm-req" aria-hidden="true">*</span>' : '' ) . '</label>';

			if ( '' !== $external ) {
				echo '<input type="text" id="' . esc_attr( $id ) . '" class="regular-text" value="' . esc_attr__( 'Set in wp-config.php', 'shivbodh-mail' ) . '" disabled>';
			} elseif ( 'select' === $type ) {
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
				foreach ( (array) $field['options'] as $option => $text ) {
					echo '<option value="' . esc_attr( (string) $option ) . '" ' . selected( (string) $value, (string) $option, false ) . '>' . esc_html( $text ) . '</option>';
				}
				echo '</select>';
			} elseif ( 'password' === $type || ! empty( $field['secret'] ) ) {
				$has = ! empty( $state['has_secret'] );
				echo '<input type="password" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" class="regular-text" autocomplete="new-password" spellcheck="false" value="" placeholder="' . esc_attr( $has ? __( 'Saved — leave empty to keep', 'shivbodh-mail' ) : '' ) . '"' . ( ! empty( $field['required'] ) && ! $has ? ' required' : '' ) . '>';
				if ( $has && ! empty( $state['clear_name'] ) ) {
					echo '<label class="sbm-check sbm-clear"><input type="checkbox" name="' . esc_attr( $state['clear_name'] ) . '" value="1"> ' . esc_html__( 'Remove saved value', 'shivbodh-mail' ) . '</label>';
				}
			} elseif ( 'textarea' === $type ) {
				echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="4" class="large-text">' . esc_textarea( (string) $value ) . '</textarea>';
			} else {
				$input_type = 'number' === $type ? 'number' : ( 'email' === $type ? 'email' : 'text' );
				echo '<input type="' . esc_attr( $input_type ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" class="regular-text" value="' . esc_attr( (string) $value ) . '"' . ( 'number' === $type ? ' min="0" step="1" inputmode="numeric"' : '' ) . ( isset( $field['placeholder'] ) ? ' placeholder="' . esc_attr( $field['placeholder'] ) . '"' : '' ) . ( ! empty( $field['required'] ) ? ' required' : '' ) . ' autocomplete="off" spellcheck="false">';
			}
		}

		if ( '' !== $external ) {
			/* translators: %s: constant name */
			echo '<p class="description">' . esc_html( sprintf( __( 'Defined by the constant %s in wp-config.php.', 'shivbodh-mail' ), $external ) ) . '</p>';
		} elseif ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * Hidden nonce + action fields for admin-post forms.
	 *
	 * @param string $action Action (without "sbm_").
	 */
	public static function action( $action ) {
		echo '<input type="hidden" name="action" value="sbm_' . esc_attr( $action ) . '">';
		wp_nonce_field( 'sbm_' . $action );
	}

	/**
	 * A one-button form.
	 *
	 * @param string $action  Action.
	 * @param array  $hidden  Hidden fields.
	 * @param string $label   Button label.
	 * @param string $class   Button class.
	 * @param string $confirm Confirmation text.
	 */
	public static function button_form( $action, array $hidden, $label, $class = 'button', $confirm = '' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="sbm-inline-form"' . ( '' !== $confirm ? ' data-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>';
		self::action( $action );
		foreach ( $hidden as $key => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $value ) . '">';
		}
		echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}
}
