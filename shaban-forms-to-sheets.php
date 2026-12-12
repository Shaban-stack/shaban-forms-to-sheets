<?php
/**
 * Plugin Name:       Shaban Forms to Sheets
 * Description:       Send form submissions from Elementor Pro, Contact Form 7, WPForms, Gravity Forms, Fluent Forms, Forminator, MetForm and Formidable to Google Sheets, with a setup guide, retry queue and logs.
 * Version:           1.0.2
 * Requires at least: 5.9
 * Requires PHP:      7.4
 * Author:            sitebyshaban
 * Author URI:        https://profiles.wordpress.org/sitebyshaban/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       shaban-forms-to-sheets
 *
 * @package Shaban_Forms_To_Sheets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SHABAN_FTS_VERSION', '1.0.2' );

/**
 * Main plugin class.
 */
final class Shaban_FTS {

	const OPT_CONN  = 'shaban_fts_connections';
	const OPT_LOGS  = 'shaban_fts_logs';
	const OPT_SET   = 'shaban_fts_settings';
	const OPT_ERR   = 'shaban_fts_last_error';
	const SLUG      = 'shaban-forms-to-sheets';
	const MAX_LOGS  = 100;

	/**
	 * Single instance.
	 *
	 * @var Shaban_FTS|null
	 */
	private static $instance = null;

	/**
	 * Signatures of submissions already handled in this request.
	 *
	 * @var array
	 */
	private $seen = array();

	/**
	 * Admin page hook suffix.
	 *
	 * @var string
	 */
	private $page_hook = '';

	/**
	 * Get the single instance.
	 *
	 * @return Shaban_FTS
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register hooks.
	 */
	private function __construct() {
		// Form plugin adapters. A hook only fires if that form plugin is active.
		add_action( 'elementor_pro/forms/new_record', array( $this, 'from_elementor' ), 10, 2 );
		add_action( 'wpcf7_mail_sent', array( $this, 'from_cf7' ), 10, 1 );
		add_action( 'wpforms_process_complete', array( $this, 'from_wpforms' ), 10, 4 );
		add_action( 'gform_after_submission', array( $this, 'from_gravity' ), 10, 2 );
		add_action( 'fluentform/submission_inserted', array( $this, 'from_fluent' ), 10, 3 );
		add_action( 'fluentform_submission_inserted', array( $this, 'from_fluent' ), 10, 3 );
		add_filter( 'forminator_custom_form_submit_field_data', array( $this, 'from_forminator' ), 10, 2 );
		add_action( 'metform_after_store_form_data', array( $this, 'from_metform' ), 10, 4 );
		add_action( 'frm_after_create_entry', array( $this, 'from_formidable' ), 30, 2 );

		add_action( 'shaban_fts_send_job', array( $this, 'send_job' ) );

		if ( is_admin() ) {
			add_action( 'admin_menu', array( $this, 'admin_menu' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
			add_action( 'admin_post_shaban_fts_save_connections', array( $this, 'save_connections' ) );
			add_action( 'admin_post_shaban_fts_save_settings', array( $this, 'save_settings' ) );
			add_action( 'admin_post_shaban_fts_test', array( $this, 'handle_test' ) );
			add_action( 'admin_post_shaban_fts_retry', array( $this, 'handle_retry' ) );
			add_action( 'admin_post_shaban_fts_clear_logs', array( $this, 'handle_clear_logs' ) );
			add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'action_links' ) );
			add_filter( 'plugin_row_meta', array( $this, 'row_meta' ), 10, 2 );
		}
	}

	/* ------------------------------------------------------------------
	 * Form plugin adapters
	 * ------------------------------------------------------------------ */

	/**
	 * Elementor Pro form.
	 *
	 * @param object $record  Form record.
	 * @param object $handler Ajax handler.
	 */
	public function from_elementor( $record, $handler ) {
		try {
			$fields = array();
			foreach ( (array) $record->get( 'fields' ) as $id => $f ) {
				$label            = ! empty( $f['title'] ) ? $f['title'] : $id;
				$fields[ $label ] = isset( $f['value'] ) ? $f['value'] : '';
			}
			$this->handle( 'elementor', (string) $record->get_form_settings( 'form_name' ), (string) $record->get_form_settings( 'id' ), $fields );
		} catch ( \Throwable $e ) {
			$this->remember_error( $e );
		}
	}

	/**
	 * Contact Form 7.
	 *
	 * @param object $form Contact form object.
	 */
	public function from_cf7( $form ) {
		try {
			if ( ! class_exists( 'WPCF7_Submission' ) ) {
				return;
			}
			$submission = WPCF7_Submission::get_instance();
			if ( ! $submission ) {
				return;
			}
			$this->handle( 'cf7', (string) $form->title(), (string) $form->id(), (array) $submission->get_posted_data() );
		} catch ( \Throwable $e ) {
			$this->remember_error( $e );
		}
	}

	/**
	 * WPForms.
	 *
	 * @param array $fields    Processed fields.
	 * @param array $entry     Raw entry.
	 * @param array $form_data Form settings.
	 * @param int   $entry_id  Entry ID.
	 */
	public function from_wpforms( $fields, $entry, $form_data, $entry_id ) {
		try {
			$skip = array( 'divider', 'html', 'pagebreak', 'captcha', 'hcaptcha', 'turnstile', 'password' );
			$out  = array();
			foreach ( (array) $fields as $f ) {
				if ( empty( $f['name'] ) || ! isset( $f['value'] ) ) {
					continue;
				}
				$type = isset( $f['type'] ) ? $f['type'] : '';
				if ( in_array( $type, $skip, true ) ) {
					continue;
				}
				if ( 'name' === $type && ( isset( $f['first'] ) || isset( $f['last'] ) ) ) {
					// Name field with separate parts.
					$out[ $f['name'] ] = array(
						'First'  => isset( $f['first'] ) ? $f['first'] : '',
						'Middle' => isset( $f['middle'] ) ? $f['middle'] : '',
						'Last'   => isset( $f['last'] ) ? $f['last'] : '',
					);
				} elseif ( 'address' === $type && isset( $f['address1'] ) ) {
					$out[ $f['name'] ] = array(
						'Address Line 1' => $f['address1'],
						'Address Line 2' => isset( $f['address2'] ) ? $f['address2'] : '',
						'City'           => isset( $f['city'] ) ? $f['city'] : '',
						'State'          => isset( $f['state'] ) ? $f['state'] : '',
						'Postal Code'    => isset( $f['postal'] ) ? $f['postal'] : '',
						'Country'        => isset( $f['country'] ) ? $f['country'] : '',
					);
				} else {
					$out[ $f['name'] ] = $f['value'];
				}
			}
			$title = isset( $form_data['settings']['form_title'] ) ? $form_data['settings']['form_title'] : '';
			$id    = isset( $form_data['id'] ) ? $form_data['id'] : '';
			$this->handle( 'wpforms', (string) $title, (string) $id, $out );
		} catch ( \Throwable $e ) {
			$this->remember_error( $e );
		}
	}

	/**
	 * Gravity Forms.
	 *
	 * @param array $entry Entry.
	 * @param array $form  Form.
	 */
	public function from_gravity( $entry, $form ) {
		try {
			$skip = array( 'page', 'section', 'html', 'captcha', 'password', 'creditcard' );
			$out  = array();
			foreach ( (array) $form['fields'] as $field ) {
				if ( in_array( $field->type, $skip, true ) || '' === (string) $field->label ) {
					continue;
				}
				if ( in_array( $field->type, array( 'name', 'address' ), true ) && ! empty( $field->inputs ) && is_array( $field->inputs ) ) {
					// Name and address fields have one input per part.
					$parts = array();
					foreach ( $field->inputs as $input ) {
						if ( ! empty( $input['isHidden'] ) || ! isset( $input['id'], $input['label'] ) ) {
							continue;
						}
						$key                      = (string) $input['id'];
						$parts[ $input['label'] ] = isset( $entry[ $key ] ) ? $entry[ $key ] : '';
					}
					$val = $parts;
				} elseif ( method_exists( $field, 'get_value_export' ) ) {
					$val = $field->get_value_export( $entry );
				} else {
					$val = isset( $entry[ (string) $field->id ] ) ? $entry[ (string) $field->id ] : '';
				}
				$out[ $field->label ] = $val;
			}
			$this->handle( 'gravity', (string) $form['title'], (string) $form['id'], $out );
		} catch ( \Throwable $e ) {
			$this->remember_error( $e );
		}
	}

	/**
	 * Fluent Forms.
	 *
	 * @param int          $insert_id Submission ID.
	 * @param array        $form_data Submitted data.
	 * @param object|mixed $form      Form object.
	 */
	public function from_fluent( $insert_id, $form_data, $form ) {
		try {
			$title = ( is_object( $form ) && isset( $form->title ) ) ? $form->title : '';
			$id    = ( is_object( $form ) && isset( $form->id ) ) ? $form->id : '';

			// Field names are internal keys, so read the labels from the form definition.
			$labels = array();
			if ( is_object( $form ) && ! empty( $form->form_fields ) ) {
				$def = json_decode( (string) $form->form_fields, true );
				if ( is_array( $def ) ) {
					$this->collect_labels( $def, $labels );
				}
			}
			$this->handle( 'fluent', (string) $title, (string) $id, (array) $form_data, $labels );
		} catch ( \Throwable $e ) {
			$this->remember_error( $e );
		}
	}

	/**
	 * Walk a Fluent Forms definition and map field names to labels.
	 *
	 * @param mixed $node   Definition node.
	 * @param array $labels Map of field name => label (by reference).
	 */
	private function collect_labels( $node, &$labels ) {
		if ( ! is_array( $node ) ) {
			return;
		}
		if ( isset( $node['attributes']['name'], $node['settings']['label'] ) && is_string( $node['attributes']['name'] ) && is_string( $node['settings']['label'] ) && '' !== trim( $node['settings']['label'] ) ) {
			$labels[ $node['attributes']['name'] ] = trim( wp_strip_all_tags( $node['settings']['label'] ) );
		}
		foreach ( $node as $child ) {
			if ( is_array( $child ) ) {
				$this->collect_labels( $child, $labels );
			}
		}
	}

	/**
	 * Forminator (filter, so the data is returned unchanged).
	 *
	 * @param array $field_data Field data.
	 * @param int   $form_id    Form ID.
	 * @return array
	 */
	public function from_forminator( $field_data, $form_id ) {
		try {
			$out = array();
			foreach ( (array) $field_data as $row ) {
				if ( is_array( $row ) && isset( $row['name'] ) ) {
					$out[ $row['name'] ] = isset( $row['value'] ) ? $row['value'] : '';
				}
			}
			$this->handle( 'forminator', (string) get_the_title( $form_id ), (string) $form_id, $out );
		} catch ( \Throwable $e ) {
			$this->remember_error( $e );
		}
		return $field_data;
	}

	/**
	 * MetForm.
	 *
	 * @param int   $form_id       Form ID.
	 * @param array $form_data     Submitted data.
	 * @param array $form_settings Form settings.
	 * @param array $attributes    Attributes.
	 */
	public function from_metform( $form_id, $form_data, $form_settings = array(), $attributes = array() ) {
		try {
			$this->handle( 'metform', (string) get_the_title( $form_id ), (string) $form_id, (array) $form_data );
		} catch ( \Throwable $e ) {
			$this->remember_error( $e );
		}
	}

	/**
	 * Formidable Forms.
	 *
	 * @param int $entry_id Entry ID.
	 * @param int $form_id  Form ID.
	 */
	public function from_formidable( $entry_id, $form_id ) {
		try {
			if ( ! class_exists( 'FrmEntry' ) || ! class_exists( 'FrmField' ) ) {
				return;
			}
			$entry = FrmEntry::getOne( $entry_id, true );
			if ( ! $entry ) {
				return;
			}
			$skip = array( 'divider', 'end_divider', 'html', 'break', 'captcha', 'submit', 'summary', 'credit_card', 'password' );
			$out  = array();
			foreach ( FrmField::get_all_for_form( $form_id ) as $field ) {
				if ( in_array( $field->type, $skip, true ) ) {
					continue;
				}
				$out[ $field->name ] = isset( $entry->metas[ $field->id ] ) ? $entry->metas[ $field->id ] : '';
			}
			$title = '';
			if ( class_exists( 'FrmForm' ) ) {
				$form  = FrmForm::getOne( $form_id );
				$title = $form ? $form->name : '';
			}
			$this->handle( 'formidable', (string) $title, (string) $form_id, $out );
		} catch ( \Throwable $e ) {
			$this->remember_error( $e );
		}
	}

	/* ------------------------------------------------------------------
	 * Core: match connections, build payload, queue
	 * ------------------------------------------------------------------ */

	/**
	 * Handle a submission from any adapter.
	 *
	 * @param string $source Form plugin key.
	 * @param string $title  Form title or name.
	 * @param string $id     Form ID.
	 * @param array  $fields Field label => value.
	 * @param array  $labels Optional map of internal field names to labels.
	 */
	private function handle( $source, $title, $id, $fields, $labels = array() ) {
		$fields = $this->normalize( $fields, $labels );
		if ( empty( $fields ) ) {
			return;
		}
		// Some form plugins fire more than one hook for the same submission.
		$sig = md5( $source . '|' . $id . '|' . wp_json_encode( $fields ) );
		if ( isset( $this->seen[ $sig ] ) ) {
			return;
		}
		$this->seen[ $sig ] = true;

		foreach ( $this->get_connections() as $c ) {
			if ( empty( $c['enabled'] ) || '' === $c['url'] || ! $this->matches( $c, $source, $title, $id ) ) {
				continue;
			}
			$payload = array(
				'form'   => '' !== $c['sheet_name'] ? $c['sheet_name'] : ( '' !== $title ? $title : 'Form' ),
				'fields' => $this->shape_fields( $c, $fields ),
			);
			if ( '' !== $c['sheet_id'] ) {
				$payload['sheetId'] = $c['sheet_id'];
			}
			$this->queue( $c, $title, $payload );
		}
	}

	/**
	 * Clean the submitted fields. Combined fields (such as a name with first and
	 * last parts) become one column per part when splitting is switched on.
	 *
	 * @param array $fields Raw fields.
	 * @param array $labels Optional map of internal field names to labels.
	 * @return array
	 */
	private function normalize( $fields, $labels = array() ) {
		$settings = $this->get_settings();
		$split    = ! empty( $settings['split_fields'] );
		$skip     = array( 'g-recaptcha-response', 'h-captcha-response', 'cf-turnstile-response', 'nonce' );
		$out      = array();
		foreach ( (array) $fields as $k => $v ) {
			$k = trim( wp_strip_all_tags( (string) $k ) );
			if ( '' === $k || '_' === $k[0] || in_array( strtolower( $k ), $skip, true ) || $this->is_sensitive_key( $k ) ) {
				continue;
			}
			$label = isset( $labels[ $k ] ) ? $labels[ $k ] : $k;
			if ( $split && $this->is_assoc( $v ) ) {
				$this->expand( $out, $label, $v, $labels, 1 );
				continue;
			}
			$out[ $label ] = mb_substr( $this->flatten( $v ), 0, 5000 );
		}
		return $out;
	}

	/**
	 * Add one column per part of a combined field.
	 *
	 * @param array  $out    Result (by reference).
	 * @param string $prefix Column name so far.
	 * @param array  $arr    Parts of the field.
	 * @param array  $labels Optional map of internal names to labels.
	 * @param int    $depth  Nesting level.
	 */
	private function expand( &$out, $prefix, $arr, $labels, $depth ) {
		foreach ( $arr as $sk => $sv ) {
			$sk = trim( (string) $sk );
			if ( '' === $sk || '_' === $sk[0] || $this->is_sensitive_key( $sk ) ) {
				continue;
			}
			$name = $prefix . ' - ' . ( isset( $labels[ $sk ] ) ? $labels[ $sk ] : $this->pretty( $sk ) );
			if ( $depth < 2 && $this->is_assoc( $sv ) ) {
				$this->expand( $out, $name, $sv, $labels, $depth + 1 );
				continue;
			}
			$val = mb_substr( $this->flatten( $sv ), 0, 5000 );
			if ( '' !== $val ) {
				$out[ $name ] = $val;
			}
		}
	}

	/**
	 * Is this an array with named keys (a combined field), not a plain list?
	 *
	 * @param mixed $v Value.
	 * @return bool
	 */
	private function is_assoc( $v ) {
		return is_array( $v ) && array() !== $v && array_keys( $v ) !== range( 0, count( $v ) - 1 );
	}

	/**
	 * Turn a key like first_name into First Name. Readable labels are kept as they are.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private function pretty( $key ) {
		if ( preg_match( '/[_-]/', $key ) || strtolower( $key ) === $key ) {
			return ucwords( trim( str_replace( array( '_', '-' ), ' ', $key ) ) );
		}
		return $key;
	}

	/**
	 * Field names that must never be sent.
	 *
	 * @param string $key Field name.
	 * @return bool
	 */
	private function is_sensitive_key( $key ) {
		return 1 === preg_match( '/password|passcode|\bpwd\b|\bcvv\b|\bcvc\b|card[\s_-]?number/i', $key );
	}

	/**
	 * Turn any value into a plain string.
	 *
	 * @param mixed $v Value.
	 * @return string
	 */
	private function flatten( $v ) {
		if ( is_array( $v ) ) {
			$parts = array();
			foreach ( $v as $item ) {
				$s = $this->flatten( $item );
				if ( '' !== $s ) {
					$parts[] = $s;
				}
			}
			return implode( ', ', $parts );
		}
		if ( is_bool( $v ) ) {
			return $v ? 'Yes' : 'No';
		}
		if ( is_scalar( $v ) ) {
			return trim( wp_strip_all_tags( (string) $v ) );
		}
		return '';
	}

	/**
	 * Does a connection apply to this form?
	 *
	 * @param array  $c      Connection.
	 * @param string $source Form plugin key.
	 * @param string $title  Form title.
	 * @param string $id     Form ID.
	 * @return bool
	 */
	private function matches( $c, $source, $title, $id ) {
		if ( 'any' !== $c['plugin'] && $c['plugin'] !== $source ) {
			return false;
		}
		$m = trim( (string) $c['match'] );
		if ( '' === $m || '*' === $m ) {
			return true;
		}
		$title = strtolower( trim( $title ) );
		$id    = strtolower( trim( $id ) );
		foreach ( explode( ',', $m ) as $part ) {
			$p = strtolower( trim( $part ) );
			if ( '' !== $p && ( $p === $title || $p === $id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Apply rename and exclude rules.
	 *
	 * @param array $c      Connection.
	 * @param array $fields Fields.
	 * @return array
	 */
	private function shape_fields( $c, $fields ) {
		$omit = array();
		foreach ( explode( ',', (string) $c['omit'] ) as $e ) {
			$e = strtolower( trim( $e ) );
			if ( '' !== $e ) {
				$omit[] = $e;
			}
		}
		$map = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $c['rename'] ) as $line ) {
			if ( false === strpos( $line, '=' ) ) {
				continue;
			}
			list( $a, $b ) = array_map( 'trim', explode( '=', $line, 2 ) );
			if ( '' !== $a && '' !== $b ) {
				$map[ strtolower( $a ) ] = $b;
			}
		}
		$out = array();
		foreach ( $fields as $k => $v ) {
			$lk = strtolower( $k );
			if ( in_array( $lk, $omit, true ) ) {
				continue;
			}
			$out[ isset( $map[ $lk ] ) ? $map[ $lk ] : $k ] = $v;
		}
		return $out;
	}

	/* ------------------------------------------------------------------
	 * Data helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Default values for a connection.
	 *
	 * @return array
	 */
	private function conn_defaults() {
		return array(
			'id'         => '',
			'enabled'    => 1,
			'label'      => '',
			'plugin'     => 'any',
			'match'      => '*',
			'url'        => '',
			'secret'     => '',
			'sheet_name' => '',
			'sheet_id'   => '',
			'rename'     => '',
			'omit'       => '',
		);
	}

	/**
	 * Supported form plugins.
	 *
	 * @return array
	 */
	private function sources() {
		return array(
			'any'        => __( 'Any supported form plugin', 'shaban-forms-to-sheets' ),
			'elementor'  => __( 'Elementor Pro Forms', 'shaban-forms-to-sheets' ),
			'cf7'        => __( 'Contact Form 7', 'shaban-forms-to-sheets' ),
			'wpforms'    => __( 'WPForms', 'shaban-forms-to-sheets' ),
			'gravity'    => __( 'Gravity Forms', 'shaban-forms-to-sheets' ),
			'fluent'     => __( 'Fluent Forms', 'shaban-forms-to-sheets' ),
			'forminator' => __( 'Forminator', 'shaban-forms-to-sheets' ),
			'metform'    => __( 'MetForm', 'shaban-forms-to-sheets' ),
			'formidable' => __( 'Formidable Forms', 'shaban-forms-to-sheets' ),
		);
	}

	/**
	 * Is a form plugin active?
	 *
	 * @param string $key Form plugin key.
	 * @return bool
	 */
	private function detect( $key ) {
		switch ( $key ) {
			case 'elementor':
				return defined( 'ELEMENTOR_PRO_VERSION' );
			case 'cf7':
				return defined( 'WPCF7_VERSION' );
			case 'wpforms':
				return function_exists( 'wpforms' );
			case 'gravity':
				return class_exists( 'GFForms' );
			case 'fluent':
				return defined( 'FLUENTFORM' );
			case 'forminator':
				return defined( 'FORMINATOR_VERSION' );
			case 'metform':
				return defined( 'METFORM_VERSION' ) || class_exists( 'MetForm\Plugin' );
			case 'formidable':
				return class_exists( 'FrmAppHelper' );
		}
		return false;
	}

	/**
	 * Saved connections.
	 *
	 * @return array
	 */
	public function get_connections() {
		$raw = get_option( self::OPT_CONN, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $c ) {
			$out[] = wp_parse_args( (array) $c, $this->conn_defaults() );
		}
		return $out;
	}

	/**
	 * Find one connection by ID.
	 *
	 * @param string $id Connection ID.
	 * @return array|null
	 */
	private function find_connection( $id ) {
		foreach ( $this->get_connections() as $c ) {
			if ( $c['id'] === $id ) {
				return $c;
			}
		}
		return null;
	}

	/**
	 * Plugin settings with defaults.
	 *
	 * @return array
	 */
	private function get_settings() {
		return wp_parse_args(
			get_option( self::OPT_SET, array() ),
			array(
				'mode'        => 'background',
				'alert'       => 1,
				'alert_email' => get_option( 'admin_email' ),
				'delete_data' => 0,
				'split_fields' => 1,
			)
		);
	}

	/**
	 * Saved log entries.
	 *
	 * @return array
	 */
	private function get_logs() {
		$l = get_option( self::OPT_LOGS, array() );
		return is_array( $l ) ? $l : array();
	}

	/**
	 * Save log entries (newest first, capped).
	 *
	 * @param array $logs Log entries.
	 */
	private function save_logs( $logs ) {
		update_option( self::OPT_LOGS, array_slice( array_values( $logs ), 0, self::MAX_LOGS ), false );
	}

	/**
	 * Keep the last adapter error so it can be shown in the Logs tab.
	 *
	 * @param \Throwable $e Error.
	 */
	private function remember_error( $e ) {
		update_option(
			self::OPT_ERR,
			array(
				'time' => time(),
				'msg'  => mb_substr( $e->getMessage(), 0, 300 ),
			),
			false
		);
	}

	/**
	 * Is this an https URL on a Google host?
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private function is_google_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( empty( $parts['scheme'] ) || 'https' !== $parts['scheme'] || empty( $parts['host'] ) ) {
			return false;
		}
		return 1 === preg_match( '/(^|\.)google(usercontent)?\.com$/', strtolower( $parts['host'] ) );
	}

	/* ------------------------------------------------------------------
	 * Queue, sending, retries
	 * ------------------------------------------------------------------ */

	/**
	 * Add a send to the log and start it.
	 *
	 * @param array  $c       Connection.
	 * @param string $title   Form title.
	 * @param array  $payload Payload without secret.
	 */
	private function queue( $c, $title, $payload ) {
		$id   = strtolower( wp_generate_password( 10, false ) );
		$logs = $this->get_logs();
		array_unshift(
			$logs,
			array(
				'id'       => $id,
				'time'     => time(),
				'conn'     => $c['id'],
				'label'    => $c['label'],
				'form'     => $title,
				'status'   => 'pending',
				'attempts' => 0,
				'msg'      => __( 'Waiting to send', 'shaban-forms-to-sheets' ),
				'payload'  => $payload,
			)
		);
		$this->save_logs( $logs );

		$s = $this->get_settings();
		if ( 'instant' === $s['mode'] ) {
			$this->send_job( $id );
		} else {
			wp_schedule_single_event( time(), 'shaban_fts_send_job', array( $id ) );
			spawn_cron();
		}
	}

	/**
	 * Send one queued entry, with retries.
	 *
	 * @param string $id Log entry ID.
	 */
	public function send_job( $id ) {
		$logs  = $this->get_logs();
		$entry = null;
		foreach ( $logs as $l ) {
			if ( isset( $l['id'] ) && $l['id'] === $id ) {
				$entry = $l;
				break;
			}
		}
		if ( ! $entry || 'sent' === $entry['status'] || empty( $entry['payload'] ) ) {
			return;
		}

		$conn              = $this->find_connection( $entry['conn'] );
		$entry['attempts'] = (int) $entry['attempts'] + 1;

		if ( ! $conn ) {
			$res = $this->fail( __( 'This connection was deleted.', 'shaban-forms-to-sheets' ), false );
		} else {
			$res = $this->post_to_google( $conn, $entry['payload'] );
		}

		$alert = false;
		if ( $res['ok'] ) {
			$entry['status'] = 'sent';
			$entry['msg']    = __( 'Sent to Google Sheets', 'shaban-forms-to-sheets' );
			unset( $entry['payload'] );
		} else {
			$entry['msg'] = $res['msg'];
			if ( $res['retry'] && $entry['attempts'] < 3 ) {
				$entry['status'] = 'retrying';
				$delays          = array( 0, 120, 900 );
				wp_schedule_single_event( time() + $delays[ $entry['attempts'] ], 'shaban_fts_send_job', array( $id ) );
			} else {
				$entry['status'] = 'failed';
				$alert           = true;
			}
		}

		$logs = $this->get_logs();
		foreach ( $logs as $i => $l ) {
			if ( isset( $l['id'] ) && $l['id'] === $id ) {
				$logs[ $i ] = $entry;
				break;
			}
		}
		$this->save_logs( $logs );

		if ( $alert ) {
			$this->maybe_alert( $entry );
		}
	}

	/**
	 * Build a failed result.
	 *
	 * @param string $msg   Message.
	 * @param bool   $retry Whether to try again later.
	 * @return array
	 */
	private function fail( $msg, $retry ) {
		return array(
			'ok'    => false,
			'msg'   => $msg,
			'retry' => $retry,
		);
	}

	/**
	 * Send a payload to the Google Apps Script web app.
	 *
	 * @param array $conn    Connection.
	 * @param array $payload Payload without secret.
	 * @return array
	 */
	private function post_to_google( $conn, $payload ) {
		if ( ! $this->is_google_url( $conn['url'] ) ) {
			return $this->fail( __( 'The Web App URL is not a valid Google Apps Script address.', 'shaban-forms-to-sheets' ), false );
		}
		$payload['secret'] = $conn['secret'];

		$res = wp_safe_remote_post(
			$conn['url'],
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode( $payload ),
			)
		);
		if ( is_wp_error( $res ) ) {
			/* translators: %s: error message */
			return $this->fail( sprintf( __( 'Connection problem: %s', 'shaban-forms-to-sheets' ), $res->get_error_message() ), true );
		}

		$code = (int) wp_remote_retrieve_response_code( $res );

		// Apps Script answers a POST with a redirect to the result. Follow it with GET.
		if ( $code >= 300 && $code < 400 ) {
			$loc = wp_remote_retrieve_header( $res, 'location' );
			if ( is_array( $loc ) ) {
				$loc = reset( $loc );
			}
			if ( ! $loc ) {
				return $this->fail( __( 'Google redirected without a location.', 'shaban-forms-to-sheets' ), true );
			}
			if ( false !== strpos( $loc, 'accounts.google.com' ) ) {
				return $this->fail( __( 'Google asked for a sign-in. In Apps Script set "Who has access" to Anyone, then deploy a new version.', 'shaban-forms-to-sheets' ), false );
			}
			if ( ! $this->is_google_url( $loc ) ) {
				return $this->fail( __( 'Google redirected to an unexpected address.', 'shaban-forms-to-sheets' ), false );
			}
			$res = wp_safe_remote_get( $loc, array( 'timeout' => 20 ) );
			if ( is_wp_error( $res ) ) {
				/* translators: %s: error message */
				return $this->fail( sprintf( __( 'Connection problem: %s', 'shaban-forms-to-sheets' ), $res->get_error_message() ), true );
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
		}

		$body = trim( wp_strip_all_tags( (string) wp_remote_retrieve_body( $res ) ) );

		if ( 200 === $code && 'ok' === $body ) {
			return array(
				'ok'    => true,
				'msg'   => 'Sent',
				'retry' => false,
			);
		}
		if ( 200 === $code && 0 === strpos( $body, 'denied' ) ) {
			return $this->fail( __( 'The secret does not match the one in your Google script. Copy it again into both places.', 'shaban-forms-to-sheets' ), false );
		}
		if ( 200 === $code && 0 === strpos( $body, 'error' ) ) {
			/* translators: %s: error text returned by the Google script */
			return $this->fail( sprintf( __( 'Google script error: %s', 'shaban-forms-to-sheets' ), mb_substr( $body, 0, 200 ) ), false );
		}
		if ( 404 === $code ) {
			return $this->fail( __( 'Web App URL not found (404). Check that the URL is correct and ends with /exec.', 'shaban-forms-to-sheets' ), false );
		}
		if ( 401 === $code || 403 === $code ) {
			/* translators: %d: HTTP status code */
			return $this->fail( sprintf( __( 'Google refused access (%d). Set "Who has access" to Anyone and deploy a new version.', 'shaban-forms-to-sheets' ), $code ), false );
		}
		if ( $code >= 500 || 429 === $code ) {
			/* translators: %d: HTTP status code */
			return $this->fail( sprintf( __( 'Google returned %d. Will try again.', 'shaban-forms-to-sheets' ), $code ), true );
		}
		/* translators: 1: HTTP status code, 2: start of the response text */
		return $this->fail( sprintf( __( 'Unexpected response (%1$d): %2$s', 'shaban-forms-to-sheets' ), $code, mb_substr( $body, 0, 120 ) ), false );
	}

	/**
	 * Email the admin when a send has failed for good (max one per hour).
	 *
	 * @param array $entry Log entry.
	 */
	private function maybe_alert( $entry ) {
		$s = $this->get_settings();
		if ( empty( $s['alert'] ) || ! is_email( $s['alert_email'] ) || get_transient( 'shaban_fts_alert_sent' ) ) {
			return;
		}
		set_transient( 'shaban_fts_alert_sent', 1, HOUR_IN_SECONDS );

		$body  = __( 'A form submission could not be sent to Google Sheets.', 'shaban-forms-to-sheets' ) . "\n\n";
		/* translators: %s: site URL */
		$body .= sprintf( __( 'Site: %s', 'shaban-forms-to-sheets' ), home_url() ) . "\n";
		/* translators: %s: connection name */
		$body .= sprintf( __( 'Connection: %s', 'shaban-forms-to-sheets' ), $entry['label'] ) . "\n";
		/* translators: %s: form name */
		$body .= sprintf( __( 'Form: %s', 'shaban-forms-to-sheets' ), $entry['form'] ) . "\n";
		/* translators: %s: reason the send failed */
		$body .= sprintf( __( 'Reason: %s', 'shaban-forms-to-sheets' ), $entry['msg'] ) . "\n\n";
		/* translators: %s: link to the Logs page */
		$body .= sprintf( __( 'Fix the problem and press Retry here: %s', 'shaban-forms-to-sheets' ), admin_url( 'admin.php?page=' . self::SLUG . '&tab=logs' ) ) . "\n\n";
		$body .= __( '(You get at most one of these emails per hour.)', 'shaban-forms-to-sheets' ) . "\n";

		/* translators: %s: site name */
		$subject = sprintf( __( '[%s] Google Sheets send failed', 'shaban-forms-to-sheets' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		wp_mail( $s['alert_email'], $subject, $body );
	}

	/* ------------------------------------------------------------------
	 * Admin: handlers
	 * ------------------------------------------------------------------ */

	/**
	 * Redirect back to a tab with a notice.
	 *
	 * @param string $tab  Tab key.
	 * @param string $type success, warning or error.
	 * @param string $msg  Message.
	 */
	private function back( $tab, $type, $msg ) {
		set_transient( 'shaban_fts_notice_' . get_current_user_id(), array( $type, $msg ), 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&tab=' . $tab ) );
		exit;
	}

	/**
	 * Save connections.
	 */
	public function save_connections() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'shaban-forms-to-sheets' ) );
		}
		check_admin_referer( 'shaban_fts_save_connections' );

		$out  = array();
		$warn = array();
		$src  = $this->sources();
		$rows = array();
		if ( isset( $_POST['shaban_fts_conn'] ) && is_array( $_POST['shaban_fts_conn'] ) ) {
			$rows = map_deep( wp_unslash( $_POST['shaban_fts_conn'] ), 'sanitize_textarea_field' );
		}

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$label = isset( $row['label'] ) ? sanitize_text_field( $row['label'] ) : '';
			$url   = isset( $row['url'] ) ? esc_url_raw( trim( $row['url'] ) ) : '';
			if ( '' === $label && '' === $url ) {
				continue;
			}
			$enabled = ! empty( $row['enabled'] ) ? 1 : 0;
			$name    = '' !== $label ? $label : __( 'Connection', 'shaban-forms-to-sheets' );

			if ( '' !== $url && 0 !== strpos( $url, 'https://script.google.com/' ) ) {
				/* translators: %s: connection name */
				$warn[]  = sprintf( __( '%s: the Web App URL must start with https://script.google.com/ so it was switched off.', 'shaban-forms-to-sheets' ), $name );
				$enabled = 0;
			} elseif ( '' !== $url && ! preg_match( '#/exec/?$#', $url ) ) {
				/* translators: %s: connection name */
				$warn[] = sprintf( __( '%s: the Web App URL should end with /exec. Check it.', 'shaban-forms-to-sheets' ), $name );
			}
			$secret = isset( $row['secret'] ) ? sanitize_text_field( $row['secret'] ) : '';
			if ( '' === $secret ) {
				/* translators: %s: connection name */
				$warn[] = sprintf( __( '%s: the secret is empty, so your Google script will reject every send.', 'shaban-forms-to-sheets' ), $name );
			}
			$plugin = ( isset( $row['plugin'] ) && isset( $src[ $row['plugin'] ] ) ) ? $row['plugin'] : 'any';
			$id     = ( isset( $row['id'] ) && preg_match( '/^[a-z0-9]{6,12}$/', $row['id'] ) ) ? $row['id'] : strtolower( wp_generate_password( 8, false ) );

			$out[] = array(
				'id'         => $id,
				'enabled'    => $enabled,
				'label'      => $label,
				'plugin'     => $plugin,
				'match'      => isset( $row['match'] ) ? sanitize_text_field( $row['match'] ) : '*',
				'url'        => $url,
				'secret'     => $secret,
				'sheet_name' => isset( $row['sheet_name'] ) ? sanitize_text_field( $row['sheet_name'] ) : '',
				'sheet_id'   => isset( $row['sheet_id'] ) ? preg_replace( '/[^A-Za-z0-9_-]/', '', $row['sheet_id'] ) : '',
				'rename'     => isset( $row['rename'] ) ? sanitize_textarea_field( $row['rename'] ) : '',
				'omit'       => isset( $row['omit'] ) ? sanitize_text_field( $row['omit'] ) : '',
			);
		}
		update_option( self::OPT_CONN, $out, false );

		if ( $warn ) {
			$this->back( 'connections', 'warning', __( 'Saved, but please check:', 'shaban-forms-to-sheets' ) . ' ' . implode( ' ', $warn ) );
		}
		$this->back( 'connections', 'success', __( 'Connections saved. Use "Send test" on a connection to check it.', 'shaban-forms-to-sheets' ) );
	}

	/**
	 * Save settings.
	 */
	public function save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'shaban-forms-to-sheets' ) );
		}
		check_admin_referer( 'shaban_fts_save_settings' );

		$email = isset( $_POST['alert_email'] ) ? sanitize_email( wp_unslash( $_POST['alert_email'] ) ) : '';
		$mode  = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'background';
		update_option(
			self::OPT_SET,
			array(
				'mode'        => 'instant' === $mode ? 'instant' : 'background',
				'alert'       => isset( $_POST['alert'] ) ? 1 : 0,
				'alert_email' => is_email( $email ) ? $email : get_option( 'admin_email' ),
				'delete_data' => isset( $_POST['delete_data'] ) ? 1 : 0,
				'split_fields' => isset( $_POST['split_fields'] ) ? 1 : 0,
			),
			false
		);
		$this->back( 'settings', 'success', __( 'Settings saved.', 'shaban-forms-to-sheets' ) );
	}

	/**
	 * Send a test row for one connection.
	 */
	public function handle_test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'shaban-forms-to-sheets' ) );
		}
		check_admin_referer( 'shaban_fts_test' );

		$id   = isset( $_GET['conn'] ) ? sanitize_key( wp_unslash( $_GET['conn'] ) ) : '';
		$conn = $this->find_connection( $id );
		if ( ! $conn ) {
			$this->back( 'connections', 'error', __( 'Save the connection first, then send a test.', 'shaban-forms-to-sheets' ) );
		}
		$sheet   = '' !== $conn['sheet_name'] ? $conn['sheet_name'] : ( '' !== $conn['label'] ? $conn['label'] : 'Test' );
		$payload = array(
			'form'   => $sheet,
			'fields' => array(
				'Name'    => 'Test submission',
				'Message' => 'Sent from Shaban Forms to Sheets on ' . home_url(),
			),
		);
		if ( '' !== $conn['sheet_id'] ) {
			$payload['sheetId'] = $conn['sheet_id'];
		}
		$res = $this->post_to_google( $conn, $payload );
		if ( $res['ok'] ) {
			/* translators: %s: sheet name */
			$this->back( 'connections', 'success', sprintf( __( 'Test sent. Open your Google Drive and look for a sheet named "%s Submissions" (or your linked sheet). You can delete the test row.', 'shaban-forms-to-sheets' ), $sheet ) );
		}
		/* translators: %s: reason the test failed */
		$this->back( 'connections', 'error', sprintf( __( 'Test failed: %s', 'shaban-forms-to-sheets' ), $res['msg'] ) );
	}

	/**
	 * Retry a failed send.
	 */
	public function handle_retry() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'shaban-forms-to-sheets' ) );
		}
		check_admin_referer( 'shaban_fts_retry' );

		$id   = isset( $_GET['log'] ) ? sanitize_key( wp_unslash( $_GET['log'] ) ) : '';
		$logs = $this->get_logs();
		$ok   = false;
		foreach ( $logs as $i => $l ) {
			if ( isset( $l['id'] ) && $l['id'] === $id && ! empty( $l['payload'] ) ) {
				$logs[ $i ]['status']   = 'pending';
				$logs[ $i ]['attempts'] = 0;
				$ok                     = true;
				break;
			}
		}
		if ( ! $ok ) {
			$this->back( 'logs', 'error', __( 'That entry cannot be retried.', 'shaban-forms-to-sheets' ) );
		}
		$this->save_logs( $logs );
		$this->send_job( $id );
		$this->back( 'logs', 'success', __( 'Retry finished. See the status below.', 'shaban-forms-to-sheets' ) );
	}

	/**
	 * Clear the log.
	 */
	public function handle_clear_logs() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'shaban-forms-to-sheets' ) );
		}
		check_admin_referer( 'shaban_fts_clear_logs' );

		delete_option( self::OPT_LOGS );
		delete_option( self::OPT_ERR );
		$this->back( 'logs', 'success', __( 'Logs cleared.', 'shaban-forms-to-sheets' ) );
	}

	/**
	 * Remove data on uninstall if the admin chose to.
	 */
	public static function uninstall() {
		$s = get_option( self::OPT_SET, array() );
		if ( ! empty( $s['delete_data'] ) ) {
			delete_option( self::OPT_CONN );
			delete_option( self::OPT_LOGS );
			delete_option( self::OPT_SET );
			delete_option( self::OPT_ERR );
		}
	}

	/* ------------------------------------------------------------------
	 * Admin: pages
	 * ------------------------------------------------------------------ */

	/**
	 * Add a Dashboard link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Dashboard', 'shaban-forms-to-sheets' ) . '</a>' );
		return $links;
	}

	/**
	 * Add a "Rate this plugin" link to this plugin's row on the Plugins screen.
	 *
	 * @param string[] $links Links shown under the plugin description.
	 * @param string   $file  Plugin file path relative to the plugins folder.
	 * @return string[]
	 */
	public function row_meta( $links, $file ) {
		if ( plugin_basename( __FILE__ ) === $file ) {
			$links[] = '<a href="' . esc_url( 'https://wordpress.org/support/plugin/shaban-forms-to-sheets/reviews/#new-post' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Rate this plugin', 'shaban-forms-to-sheets' ) . ' <span style="color:#ffb900" aria-hidden="true">★★★★★</span></a>';
		}
		return $links;
	}

	/**
	 * Register the admin menu.
	 */
	public function admin_menu() {
		$this->page_hook = add_menu_page(
			__( 'Forms to Sheets', 'shaban-forms-to-sheets' ),
			__( 'Forms to Sheets', 'shaban-forms-to-sheets' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render_page' ),
			'dashicons-media-spreadsheet',
			58
		);
	}

	/**
	 * Load CSS and JS on the plugin page only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( $hook ) {
		if ( $hook !== $this->page_hook ) {
			return;
		}
		wp_register_style( 'shaban-fts-admin', false, array(), SHABAN_FTS_VERSION );
		wp_enqueue_style( 'shaban-fts-admin' );
		wp_add_inline_style( 'shaban-fts-admin', $this->admin_css() );

		wp_register_script( 'shaban-fts-admin', false, array(), SHABAN_FTS_VERSION, true );
		wp_enqueue_script( 'shaban-fts-admin' );
		$l10n = array(
			'confirmRemove' => __( 'Remove this connection? Click Save connections afterwards to apply.', 'shaban-forms-to-sheets' ),
			'copied'        => __( 'Copied!', 'shaban-forms-to-sheets' ),
		);
		wp_add_inline_script( 'shaban-fts-admin', 'var shabanFtsL10n = ' . wp_json_encode( $l10n ) . ';' . $this->admin_js() );
	}

	/**
	 * Admin CSS.
	 *
	 * @return string
	 */
	private function admin_css() {
		return <<<'CSS'
.shaban-fts{--sfts-primary:#2563eb;--sfts-primary-dark:#1d4ed8;--sfts-ok:#16a34a;--sfts-bad:#dc2626;--sfts-warn:#d97706;--sfts-text:#1e293b;--sfts-muted:#64748b;--sfts-line:#e2e8f0;--sfts-bg:#f8fafc;max-width:1040px;color:var(--sfts-text)}
.shaban-fts *{box-sizing:border-box}
.shaban-fts .sfts-hero{display:flex;align-items:center;gap:16px;background:linear-gradient(135deg,#1e3a8a,#2563eb 60%,#38bdf8);color:#fff;border-radius:14px;padding:22px 26px;margin:16px 0 18px}
.shaban-fts .sfts-hero-icon{width:52px;height:52px;border-radius:12px;background:rgba(255,255,255,.18);display:flex;align-items:center;justify-content:center;flex:none}
.shaban-fts .sfts-hero-icon .dashicons{font-size:28px;width:28px;height:28px;color:#fff}
.shaban-fts .sfts-hero h1{color:#fff;margin:0;padding:0;font-size:22px;line-height:1.3}
.shaban-fts .sfts-hero p{margin:3px 0 0;color:rgba(255,255,255,.88);font-size:13px}
.shaban-fts .sfts-ver{margin-left:auto;background:rgba(255,255,255,.2);padding:4px 11px;border-radius:999px;font-size:12px;font-weight:600}
.shaban-fts .sfts-nav{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 18px;padding:6px;background:#fff;border:1px solid var(--sfts-line);border-radius:12px}
.shaban-fts .sfts-nav a{display:flex;align-items:center;gap:6px;padding:9px 14px;border-radius:8px;text-decoration:none;color:var(--sfts-muted);font-weight:600}
.shaban-fts .sfts-nav a:hover{background:var(--sfts-bg);color:var(--sfts-text)}
.shaban-fts .sfts-nav a.active{background:var(--sfts-primary);color:#fff}
.shaban-fts .sfts-nav .dashicons{font-size:18px;width:18px;height:18px}
.shaban-fts .sfts-dot{background:var(--sfts-bad);color:#fff;border-radius:999px;font-size:11px;line-height:1;padding:3px 7px}
.shaban-fts .notice{border-radius:8px;margin:0 0 16px}
.shaban-fts .sfts-box{background:#fff;border:1px solid var(--sfts-line);border-radius:12px;padding:20px 24px;margin:0 0 18px}
.shaban-fts .sfts-box h2{margin:0 0 6px;font-size:16px;padding:0}
.shaban-fts .sfts-sub{margin:0 0 14px;color:var(--sfts-muted)}
.shaban-fts .sfts-stats{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin:0 0 18px}
.shaban-fts .sfts-stat{background:#fff;border:1px solid var(--sfts-line);border-radius:12px;padding:16px 18px}
.shaban-fts .sfts-stat b{display:block;font-size:28px;line-height:1.1}
.shaban-fts .sfts-stat span{color:var(--sfts-muted);font-size:13px}
.shaban-fts .sfts-stat.ok b{color:var(--sfts-ok)}
.shaban-fts .sfts-stat.bad b{color:var(--sfts-bad)}
.shaban-fts .sfts-stat.warn b{color:var(--sfts-warn)}
.shaban-fts ol.sfts-steps{list-style:none;margin:0;padding:0;counter-reset:sfts}
.shaban-fts ol.sfts-steps li{counter-increment:sfts;position:relative;padding:13px 16px 13px 62px;margin:0 0 10px;background:var(--sfts-bg);border:1px solid var(--sfts-line);border-radius:10px;min-height:52px}
.shaban-fts ol.sfts-steps li:before{content:counter(sfts);position:absolute;left:16px;top:13px;width:30px;height:30px;border-radius:50%;background:var(--sfts-primary);color:#fff;font-weight:700;display:flex;align-items:center;justify-content:center}
.shaban-fts .sfts-plugins{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:12px}
.shaban-fts .sfts-plugin{border:1px solid var(--sfts-line);border-radius:10px;padding:12px 14px;background:var(--sfts-bg)}
.shaban-fts .sfts-plugin strong{display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:5px}
.shaban-fts .sfts-plugin p{margin:0;color:var(--sfts-muted);font-size:12px}
.shaban-fts details.sfts-acc{background:#fff;border:1px solid var(--sfts-line);border-radius:12px;margin:0 0 12px}
.shaban-fts details.sfts-acc>summary{cursor:pointer;padding:14px 20px;font-weight:600;font-size:14px;list-style:none;display:flex;justify-content:space-between;align-items:center}
.shaban-fts details.sfts-acc>summary::-webkit-details-marker{display:none}
.shaban-fts details.sfts-acc>summary:after{content:"+";font-size:20px;color:var(--sfts-muted)}
.shaban-fts details.sfts-acc[open]>summary:after{content:"\2212"}
.shaban-fts .sfts-acc-body{padding:0 20px 18px}
.shaban-fts .sfts-acc-body ul{list-style:disc;margin:0 0 0 20px}
.shaban-fts .sfts-acc-body li{margin-bottom:6px}
.shaban-fts table.sfts-table{border-collapse:collapse;width:100%}
.shaban-fts table.sfts-table th{text-align:left;font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:var(--sfts-muted);padding:10px 12px;border-bottom:1px solid var(--sfts-line);background:var(--sfts-bg)}
.shaban-fts table.sfts-table td{padding:11px 12px;border-bottom:1px solid var(--sfts-line);vertical-align:top}
.shaban-fts table.sfts-table tr:last-child td{border-bottom:0}
.shaban-fts .sfts-scroll{overflow-x:auto;border:1px solid var(--sfts-line);border-radius:12px;background:#fff}
.shaban-fts .sfts-badge{display:inline-block;padding:3px 10px;border-radius:999px;font-size:12px;font-weight:600;background:#e2e8f0;color:#475569}
.shaban-fts .sfts-badge.sent,.shaban-fts .sfts-badge.ok{background:#dcfce7;color:#166534}
.shaban-fts .sfts-badge.failed{background:#fee2e2;color:#991b1b}
.shaban-fts .sfts-badge.retrying,.shaban-fts .sfts-badge.pending{background:#fef3c7;color:#92400e}
.shaban-fts .sfts-empty{text-align:center;padding:36px 20px;border:2px dashed var(--sfts-line);border-radius:12px;background:#fff;margin:0 0 18px;color:var(--sfts-muted)}
.shaban-fts .sfts-empty .dashicons{font-size:36px;width:36px;height:36px;color:#94a3b8}
.shaban-fts .sfts-empty h3{margin:8px 0 4px;color:var(--sfts-text)}
.shaban-fts .sfts-card{background:#fff;border:1px solid var(--sfts-line);border-radius:12px;margin:0 0 16px;overflow:hidden}
.shaban-fts .sfts-card.off{opacity:.75}
.shaban-fts .sfts-head{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:14px 20px;background:var(--sfts-bg);border-bottom:1px solid var(--sfts-line)}
.shaban-fts .sfts-head-left{display:flex;align-items:center;gap:12px}
.shaban-fts .sfts-title{display:block;font-size:15px}
.shaban-fts .sfts-meta{display:block;color:var(--sfts-muted);font-size:12px}
.shaban-fts .sfts-body{padding:18px 20px}
.shaban-fts .sfts-actions{display:flex;gap:8px;flex:none}
.shaban-fts .sfts-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px 20px}
.shaban-fts .sfts-grid .full{grid-column:1/-1}
.shaban-fts .sfts-grid label{display:block;font-weight:600;margin-bottom:4px}
.shaban-fts .sfts-grid input[type=text],.shaban-fts .sfts-grid input[type=password],.shaban-fts .sfts-grid input[type=url],.shaban-fts .sfts-grid select,.shaban-fts .sfts-grid textarea{width:100%;max-width:none;border-radius:8px;border-color:#cbd5e1}
.shaban-fts .sfts-grid details summary{cursor:pointer;color:var(--sfts-primary);font-weight:600}
.shaban-fts .description,.shaban-fts p.description{color:var(--sfts-muted);font-size:12px;margin:4px 0 0}
.shaban-fts .sfts-switch{position:relative;display:inline-block;width:42px;height:24px;flex:none;margin:0}
.shaban-fts .sfts-switch input{opacity:0;width:0;height:0;position:absolute}
.shaban-fts .sfts-slider{position:absolute;inset:0;background:#cbd5e1;border-radius:999px;transition:.2s;cursor:pointer}
.shaban-fts .sfts-slider:before{content:"";position:absolute;width:18px;height:18px;left:3px;top:3px;background:#fff;border-radius:50%;transition:.2s}
.shaban-fts .sfts-switch input:checked+.sfts-slider{background:var(--sfts-ok)}
.shaban-fts .sfts-switch input:checked+.sfts-slider:before{transform:translateX(18px)}
.shaban-fts .sfts-switch input:focus-visible+.sfts-slider{outline:2px solid var(--sfts-primary);outline-offset:2px}
.shaban-fts .sfts-row{display:flex;justify-content:space-between;align-items:center;gap:20px;padding:16px 0;border-bottom:1px solid var(--sfts-line)}
.shaban-fts .sfts-row:last-of-type{border-bottom:0}
.shaban-fts .sfts-row p{margin:2px 0 0;color:var(--sfts-muted)}
.shaban-fts .sfts-opts{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-top:10px}
.shaban-fts .sfts-opt{display:block;border:2px solid var(--sfts-line);border-radius:10px;padding:12px 14px;cursor:pointer;background:#fff}
.shaban-fts .sfts-opt:has(input:checked){border-color:var(--sfts-primary);background:#eff6ff}
.shaban-fts .sfts-opt p{margin:4px 0 0 24px;color:var(--sfts-muted);font-size:12px}
.shaban-fts .sfts-toolbar{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin:0 0 12px}
.shaban-fts textarea.code{font-family:ui-monospace,Menlo,Consolas,monospace;font-size:12px;width:100%;height:420px;border-radius:10px;background:#0f172a;color:#e2e8f0;border:0;padding:16px}
.shaban-fts .button-primary{background:var(--sfts-primary);border-color:var(--sfts-primary);border-radius:8px}
.shaban-fts .button-primary:hover{background:var(--sfts-primary-dark);border-color:var(--sfts-primary-dark)}
.shaban-fts .button{border-radius:8px}
.shaban-fts .sfts-foot{color:var(--sfts-muted);text-align:center;margin:26px 0 8px}
@media(max-width:782px){.shaban-fts .sfts-grid,.shaban-fts .sfts-opts{grid-template-columns:1fr}.shaban-fts .sfts-stats{grid-template-columns:1fr 1fr}.shaban-fts .sfts-hero{flex-wrap:wrap}.shaban-fts .sfts-head{flex-wrap:wrap}}
CSS;
	}

	/**
	 * Admin JavaScript.
	 *
	 * @return string
	 */
	private function admin_js() {
		return <<<'JS'
document.addEventListener('DOMContentLoaded',function(){
	var wrap=document.getElementById('sfts-cards'),tpl=document.getElementById('sfts-tpl'),add=document.getElementById('sfts-add'),empty=document.getElementById('sfts-empty');
	if(wrap&&tpl&&add){
		add.addEventListener('click',function(){
			wrap.insertAdjacentHTML('beforeend',tpl.innerHTML.replace(/__i__/g,'n'+Date.now()));
			if(empty){empty.style.display='none';}
			var cards=wrap.querySelectorAll('.sfts-card');
			cards[cards.length-1].scrollIntoView({behavior:'smooth',block:'center'});
		});
		wrap.addEventListener('click',function(e){
			if(e.target.classList.contains('sfts-remove')&&window.confirm(shabanFtsL10n.confirmRemove)){
				e.target.closest('.sfts-card').remove();
				if(empty&&!wrap.querySelector('.sfts-card')){empty.style.display='';}
			}
		});
		wrap.addEventListener('change',function(e){
			if(e.target.matches('.sfts-switch input')){
				e.target.closest('.sfts-card').classList.toggle('off',!e.target.checked);
			}
		});
	}
	var ta=document.getElementById('sfts-script');
	if(ta){
		var out=document.getElementById('sfts-secret-out');
		ta.addEventListener('click',function(){ta.select();});
		out.addEventListener('click',function(){out.select();});
		document.getElementById('sfts-copy').addEventListener('click',function(){
			ta.select();document.execCommand('copy');this.textContent=shabanFtsL10n.copied;
		});
		document.getElementById('sfts-gen').addEventListener('click',function(){
			var a=new Uint8Array(24);window.crypto.getRandomValues(a);
			var s=Array.from(a).map(function(b){return b.toString(16).padStart(2,'0');}).join('');
			ta.value=ta.value.replace(/var SECRET = '.*?';/,"var SECRET = '"+s+"';");
			out.value=s;
		});
	}
});
JS;
	}

	/**
	 * Count log entries by outcome.
	 *
	 * @return array
	 */
	private function log_counts() {
		$counts = array(
			'sent'    => 0,
			'failed'  => 0,
			'waiting' => 0,
		);
		foreach ( $this->get_logs() as $l ) {
			$st = isset( $l['status'] ) ? $l['status'] : '';
			if ( 'sent' === $st ) {
				++$counts['sent'];
			} elseif ( 'failed' === $st ) {
				++$counts['failed'];
			} else {
				++$counts['waiting'];
			}
		}
		return $counts;
	}

	/**
	 * Render the admin page with tabs.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tabs = array(
			'start'       => array( __( 'Getting started', 'shaban-forms-to-sheets' ), 'dashicons-info' ),
			'connections' => array( __( 'Connections', 'shaban-forms-to-sheets' ), 'dashicons-admin-links' ),
			'script'      => array( __( 'Google script', 'shaban-forms-to-sheets' ), 'dashicons-media-code' ),
			'logs'        => array( __( 'Logs', 'shaban-forms-to-sheets' ), 'dashicons-list-view' ),
			'settings'    => array( __( 'Settings', 'shaban-forms-to-sheets' ), 'dashicons-admin-generic' ),
		);
		$tab  = sanitize_key( (string) filter_input( INPUT_GET, 'tab', FILTER_UNSAFE_RAW ) );
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'start';
		}
		$counts = $this->log_counts();

		echo '<div class="wrap shaban-fts">';
		echo '<div class="sfts-hero"><div class="sfts-hero-icon"><span class="dashicons dashicons-media-spreadsheet"></span></div><div><h1>' . esc_html__( 'Shaban Forms to Sheets', 'shaban-forms-to-sheets' ) . '</h1><p>' . esc_html__( 'Send every form submission to Google Sheets, automatically.', 'shaban-forms-to-sheets' ) . '</p></div><span class="sfts-ver">' . esc_html( 'v' . SHABAN_FTS_VERSION ) . '</span></div>';
		echo '<hr class="wp-header-end">';

		$key    = 'shaban_fts_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( $notice ) {
			delete_transient( $key );
			$class = in_array( $notice[0], array( 'success', 'warning', 'error' ), true ) ? $notice[0] : 'info';
			echo '<div class="notice notice-' . esc_attr( $class ) . '"><p>' . esc_html( $notice[1] ) . '</p></div>';
		}

		echo '<nav class="sfts-nav">';
		foreach ( $tabs as $k => $t ) {
			printf(
				'<a href="%1$s" class="%2$s"><span class="dashicons %3$s"></span>%4$s</a>',
				esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=' . $k ) ),
				esc_attr( $k === $tab ? 'active' : '' ),
				esc_attr( $t[1] ),
				esc_html( $t[0] )
			);
		}
		echo '</nav>';

		if ( 'logs' !== $tab && $counts['failed'] > 0 ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html(
				sprintf(
					/* translators: %d: number of failed sends */
					_n( '%d send has failed. Open the Logs tab to see why and retry it.', '%d sends have failed. Open the Logs tab to see why and retry them.', $counts['failed'], 'shaban-forms-to-sheets' ),
					$counts['failed']
				)
			) . '</p></div>';
		}

		switch ( $tab ) {
			case 'connections':
				$this->tab_connections();
				break;
			case 'script':
				$this->tab_script();
				break;
			case 'logs':
				$this->tab_logs();
				break;
			case 'settings':
				$this->tab_settings();
				break;
			default:
				$this->tab_start();
		}

		echo '<p class="sfts-foot">' . esc_html( 'Shaban Forms to Sheets ' . SHABAN_FTS_VERSION ) . ' &middot; ';
		echo wp_kses_post( __( 'by <a href="https://profiles.wordpress.org/sitebyshaban/" target="_blank" rel="noopener">sitebyshaban</a>', 'shaban-forms-to-sheets' ) );
		echo '</p></div>';
	}

	/**
	 * Getting started tab.
	 */
	private function tab_start() {
		$conns  = $this->get_connections();
		$src    = $this->sources();
		$counts = $this->log_counts();
		$hints  = array(
			'elementor'  => __( 'Use the Form Name: Content, then Additional Options. Give every form a unique name.', 'shaban-forms-to-sheets' ),
			'cf7'        => __( 'Use the form title from the Contact Forms list, or its ID.', 'shaban-forms-to-sheets' ),
			'wpforms'    => __( 'Use the form name (Settings, then General), or its ID.', 'shaban-forms-to-sheets' ),
			'gravity'    => __( 'Use the form title, or its ID.', 'shaban-forms-to-sheets' ),
			'fluent'     => __( 'Use the form title, or its ID.', 'shaban-forms-to-sheets' ),
			'forminator' => __( 'Use the form name from the Forms list, or its ID.', 'shaban-forms-to-sheets' ),
			'metform'    => __( 'Use the form title, or its ID.', 'shaban-forms-to-sheets' ),
			'formidable' => __( 'Use the form name, or its ID.', 'shaban-forms-to-sheets' ),
		);
		?>
		<div class="sfts-stats">
			<div class="sfts-stat"><b><?php echo esc_html( (string) count( $conns ) ); ?></b><span><?php esc_html_e( 'Connections', 'shaban-forms-to-sheets' ); ?></span></div>
			<div class="sfts-stat ok"><b><?php echo esc_html( (string) $counts['sent'] ); ?></b><span><?php esc_html_e( 'Sent', 'shaban-forms-to-sheets' ); ?></span></div>
			<div class="sfts-stat warn"><b><?php echo esc_html( (string) $counts['waiting'] ); ?></b><span><?php esc_html_e( 'Waiting', 'shaban-forms-to-sheets' ); ?></span></div>
			<div class="sfts-stat bad"><b><?php echo esc_html( (string) $counts['failed'] ); ?></b><span><?php esc_html_e( 'Failed', 'shaban-forms-to-sheets' ); ?></span></div>
		</div>

		<div class="sfts-box">
			<h2><?php esc_html_e( 'What this plugin does', 'shaban-forms-to-sheets' ); ?></h2>
			<p class="sfts-sub"><?php esc_html_e( 'When someone submits a form on your site, the answers are added as a new row in a Google Sheet. Each form gets its own sheet, and the columns are created automatically. Failed sends are retried and shown in the Logs tab.', 'shaban-forms-to-sheets' ); ?></p>
			<p><?php echo wp_kses_post( __( '<strong>You do not need the Webhook action in your form.</strong> Remove it if you added one. Your normal redirect to a thank-you page keeps working.', 'shaban-forms-to-sheets' ) ); ?></p>
		</div>

		<div class="sfts-box">
			<h2><?php esc_html_e( 'Setup in 5 steps', 'shaban-forms-to-sheets' ); ?></h2>
			<p class="sfts-sub"><?php esc_html_e( 'Step 1 to 3 are done once per Google account. Steps 4 and 5 are done on each site.', 'shaban-forms-to-sheets' ); ?></p>
			<ol class="sfts-steps">
				<li><?php echo wp_kses_post( __( '<strong>Get the Google script.</strong> Open the <em>Google script</em> tab, click <em>Generate secret</em>, then <em>Copy script</em>. Keep the secret, you need it in step 4.', 'shaban-forms-to-sheets' ) ); ?></li>
				<li><?php echo wp_kses_post( __( '<strong>Create the script in Google.</strong> Sign in with the Google account that should own the sheets, open <a href="https://script.google.com" target="_blank" rel="noopener">script.google.com</a>, click <em>New project</em>, delete the sample code and paste the script. Press Save.', 'shaban-forms-to-sheets' ) ); ?></li>
				<li><?php echo wp_kses_post( __( '<strong>Deploy it once.</strong> Click <em>Deploy &rarr; New deployment</em>, choose type <em>Web app</em>, set <em>Execute as: Me</em> and <em>Who has access: Anyone</em>, then click Deploy. Allow the permissions (Advanced &rarr; Go to project &rarr; Allow). Copy the <em>Web app URL</em>. It ends with <code>/exec</code>.', 'shaban-forms-to-sheets' ) ); ?></li>
				<li><?php echo wp_kses_post( __( '<strong>Add a connection here.</strong> Open the <em>Connections</em> tab, click <em>Add connection</em>, pick your form plugin, enter the form name (or <code>*</code> for all forms), paste the Web app URL and the secret, then Save.', 'shaban-forms-to-sheets' ) ); ?></li>
				<li><?php echo wp_kses_post( __( '<strong>Test it.</strong> Submit your real form once, then check the <em>Logs</em> tab. The status turns to Sent and a sheet appears in that Google Drive.', 'shaban-forms-to-sheets' ) ); ?></li>
			</ol>
		</div>

		<div class="sfts-box">
			<h2><?php esc_html_e( 'Supported form plugins', 'shaban-forms-to-sheets' ); ?></h2>
			<p class="sfts-sub"><?php esc_html_e( 'The form plugin must be installed and active. Here is what to enter as "Form name or ID" for each one.', 'shaban-forms-to-sheets' ); ?></p>
			<div class="sfts-plugins">
				<?php foreach ( $hints as $k => $hint ) : ?>
					<div class="sfts-plugin">
						<strong>
							<?php echo esc_html( $src[ $k ] ); ?>
							<?php if ( $this->detect( $k ) ) : ?>
								<span class="sfts-badge ok"><?php esc_html_e( 'Active', 'shaban-forms-to-sheets' ); ?></span>
							<?php else : ?>
								<span class="sfts-badge"><?php esc_html_e( 'Not found', 'shaban-forms-to-sheets' ); ?></span>
							<?php endif; ?>
						</strong>
						<p><?php echo esc_html( $hint ); ?></p>
					</div>
				<?php endforeach; ?>
			</div>
			<p class="description"><?php echo wp_kses_post( __( 'Names are not case sensitive. You can list several separated by commas, for example <code>Contact, Booking</code>. Use <code>*</code> to send every form of that plugin. Elementor forms need Elementor Pro, and Contact Form 7 sends after its own email is sent successfully.', 'shaban-forms-to-sheets' ) ); ?></p>
		</div>

		<details class="sfts-acc">
			<summary><?php esc_html_e( 'Combined fields (first name and last name)', 'shaban-forms-to-sheets' ); ?></summary>
			<div class="sfts-acc-body">
				<p><?php echo wp_kses_post( __( 'A field made of several parts, such as a Name with first and last name or an Address, gets one column per part, for example <code>Name - First Name</code> and <code>Name - Last Name</code>. Empty parts, like a missing middle name, are left out.', 'shaban-forms-to-sheets' ) ); ?></p>
				<p><?php echo wp_kses_post( __( 'You can rename these columns in a connection under <em>Advanced &rarr; Rename columns</em>, for example <code>Name - First Name = First name</code>. To get the old single column back, turn off splitting in <em>Settings</em>.', 'shaban-forms-to-sheets' ) ); ?></p>
			</div>
		</details>

		<details class="sfts-acc">
			<summary><?php esc_html_e( 'More than one form, site or Google account', 'shaban-forms-to-sheets' ); ?></summary>
			<div class="sfts-acc-body">
				<ul>
					<li><?php echo wp_kses_post( __( '<strong>Many forms, one Google account:</strong> one script and one URL. Add one connection per form, or one connection with <code>*</code> to cover all of them. Each form name gets its own sheet.', 'shaban-forms-to-sheets' ) ); ?></li>
					<li><?php echo wp_kses_post( __( '<strong>Several sites:</strong> install this plugin on each site and repeat steps 4 and 5. You can reuse the same script, URL and secret. Give each connection its own <em>Sheet name</em> in Advanced so two sites do not share a sheet.', 'shaban-forms-to-sheets' ) ); ?></li>
					<li><?php echo wp_kses_post( __( '<strong>Different Google accounts:</strong> deploy the script once in each account. Add a connection for each, with that account\'s own URL and secret.', 'shaban-forms-to-sheets' ) ); ?></li>
					<li><?php echo wp_kses_post( __( '<strong>Send to a sheet that already exists:</strong> open the connection\'s <em>Advanced</em> section and paste the sheet ID. Share that sheet with the Google account that owns the script, as Editor.', 'shaban-forms-to-sheets' ) ); ?></li>
				</ul>
			</div>
		</details>

		<details class="sfts-acc">
			<summary><?php esc_html_e( 'Common problems', 'shaban-forms-to-sheets' ); ?></summary>
			<div class="sfts-acc-body">
				<table class="sfts-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Message in Logs', 'shaban-forms-to-sheets' ); ?></th>
							<th><?php esc_html_e( 'What to do', 'shaban-forms-to-sheets' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<tr>
							<td><?php esc_html_e( 'Google asked for a sign-in', 'shaban-forms-to-sheets' ); ?></td>
							<td><?php echo wp_kses_post( __( 'In Apps Script: Deploy &rarr; Manage deployments &rarr; pencil. Set <em>Who has access</em> to Anyone, choose <em>New version</em> and Deploy.', 'shaban-forms-to-sheets' ) ); ?></td>
						</tr>
						<tr>
							<td><?php esc_html_e( 'The secret does not match', 'shaban-forms-to-sheets' ); ?></td>
							<td><?php echo wp_kses_post( __( 'The secret in the connection and the line <code>var SECRET = \'...\'</code> in the script must be identical. After changing the script, deploy a new version.', 'shaban-forms-to-sheets' ) ); ?></td>
						</tr>
						<tr>
							<td><?php esc_html_e( 'Web App URL not found (404)', 'shaban-forms-to-sheets' ); ?></td>
							<td><?php echo wp_kses_post( __( 'Use the Web app URL from the deployment, ending in <code>/exec</code>. Not the project link and not the library link.', 'shaban-forms-to-sheets' ) ); ?></td>
						</tr>
						<tr>
							<td><?php esc_html_e( 'Google script error', 'shaban-forms-to-sheets' ); ?></td>
							<td><?php esc_html_e( 'The message after it tells you the cause. Often the linked sheet is not shared with the Google account that owns the script.', 'shaban-forms-to-sheets' ); ?></td>
						</tr>
						<tr>
							<td><?php esc_html_e( 'Status stays on pending', 'shaban-forms-to-sheets' ); ?></td>
							<td><?php esc_html_e( 'WordPress cron is not running on this site. Switch to Instant sending in Settings.', 'shaban-forms-to-sheets' ); ?></td>
						</tr>
						<tr>
							<td><?php esc_html_e( 'Nothing in Logs at all', 'shaban-forms-to-sheets' ); ?></td>
							<td><?php esc_html_e( 'No connection matched. Check the form plugin and the form name, and that the connection is switched on.', 'shaban-forms-to-sheets' ); ?></td>
						</tr>
					</tbody>
				</table>
			</div>
		</details>
		<?php
	}

	/**
	 * One connection card.
	 *
	 * @param string $idx Index used in field names.
	 * @param array  $c   Connection.
	 */
	private function render_card( $idx, $c ) {
		$n     = 'shaban_fts_conn[' . $idx . ']';
		$src   = $this->sources();
		$title = '' !== $c['label'] ? $c['label'] : __( 'New connection', 'shaban-forms-to-sheets' );
		$plug  = isset( $src[ $c['plugin'] ] ) ? $src[ $c['plugin'] ] : '';
		?>
		<div class="sfts-card<?php echo empty( $c['enabled'] ) ? ' off' : ''; ?>">
			<input type="hidden" name="<?php echo esc_attr( $n ); ?>[id]" value="<?php echo esc_attr( $c['id'] ); ?>">
			<div class="sfts-head">
				<div class="sfts-head-left">
					<label class="sfts-switch" title="<?php esc_attr_e( 'Switch this connection on or off', 'shaban-forms-to-sheets' ); ?>">
						<input type="checkbox" name="<?php echo esc_attr( $n ); ?>[enabled]" value="1" <?php checked( ! empty( $c['enabled'] ) ); ?>>
						<span class="sfts-slider"></span>
					</label>
					<div>
						<strong class="sfts-title"><?php echo esc_html( $title ); ?></strong>
						<span class="sfts-meta"><?php echo esc_html( $plug . ' - ' . $c['match'] ); ?></span>
					</div>
				</div>
				<div class="sfts-actions">
					<?php if ( '' !== $c['id'] ) : ?>
						<a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=shaban_fts_test&conn=' . $c['id'] ), 'shaban_fts_test' ) ); ?>"><?php esc_html_e( 'Send test', 'shaban-forms-to-sheets' ); ?></a>
					<?php endif; ?>
					<button type="button" class="button button-small sfts-remove"><?php esc_html_e( 'Remove', 'shaban-forms-to-sheets' ); ?></button>
				</div>
			</div>
			<div class="sfts-body">
				<div class="sfts-grid">
					<div>
						<label><?php esc_html_e( 'Connection name', 'shaban-forms-to-sheets' ); ?></label>
						<input type="text" name="<?php echo esc_attr( $n ); ?>[label]" value="<?php echo esc_attr( $c['label'] ); ?>" placeholder="<?php esc_attr_e( 'e.g. Booking enquiries', 'shaban-forms-to-sheets' ); ?>">
						<p class="description"><?php esc_html_e( 'Only for you. It also names the sheet if you leave the sheet name empty and the form has no name.', 'shaban-forms-to-sheets' ); ?></p>
					</div>
					<div>
						<label><?php esc_html_e( 'Form plugin', 'shaban-forms-to-sheets' ); ?></label>
						<select name="<?php echo esc_attr( $n ); ?>[plugin]">
							<?php foreach ( $src as $k => $label ) : ?>
								<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $c['plugin'], $k ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<div>
						<label><?php esc_html_e( 'Form name or ID', 'shaban-forms-to-sheets' ); ?></label>
						<input type="text" name="<?php echo esc_attr( $n ); ?>[match]" value="<?php echo esc_attr( $c['match'] ); ?>" placeholder="<?php esc_attr_e( '* for all forms', 'shaban-forms-to-sheets' ); ?>">
						<p class="description"><?php echo wp_kses_post( __( 'Which form(s) this connection sends. <code>*</code> means all forms of the chosen plugin.', 'shaban-forms-to-sheets' ) ); ?></p>
					</div>
					<div>
						<label><?php esc_html_e( 'Secret', 'shaban-forms-to-sheets' ); ?></label>
						<input type="password" autocomplete="new-password" name="<?php echo esc_attr( $n ); ?>[secret]" value="<?php echo esc_attr( $c['secret'] ); ?>">
						<p class="description"><?php echo wp_kses_post( __( 'Must match <code>var SECRET</code> in your Google script.', 'shaban-forms-to-sheets' ) ); ?></p>
					</div>
					<div class="full">
						<label><?php esc_html_e( 'Web App URL', 'shaban-forms-to-sheets' ); ?></label>
						<input type="url" name="<?php echo esc_attr( $n ); ?>[url]" value="<?php echo esc_attr( $c['url'] ); ?>" placeholder="https://script.google.com/macros/s/.../exec">
					</div>
					<div class="full">
						<details>
							<summary><?php esc_html_e( 'Advanced (optional)', 'shaban-forms-to-sheets' ); ?></summary>
							<div class="sfts-grid" style="margin-top:12px">
								<div>
									<label><?php esc_html_e( 'Sheet name', 'shaban-forms-to-sheets' ); ?></label>
									<input type="text" name="<?php echo esc_attr( $n ); ?>[sheet_name]" value="<?php echo esc_attr( $c['sheet_name'] ); ?>" placeholder="<?php esc_attr_e( 'Default: the form name', 'shaban-forms-to-sheets' ); ?>">
									<p class="description"><?php esc_html_e( 'The sheet is created as "<name> Submissions". Forms with the same name share one sheet.', 'shaban-forms-to-sheets' ); ?></p>
								</div>
								<div>
									<label><?php esc_html_e( 'Existing sheet ID', 'shaban-forms-to-sheets' ); ?></label>
									<input type="text" name="<?php echo esc_attr( $n ); ?>[sheet_id]" value="<?php echo esc_attr( $c['sheet_id'] ); ?>" placeholder="<?php esc_attr_e( 'Use a sheet you already have', 'shaban-forms-to-sheets' ); ?>">
									<p class="description"><?php esc_html_e( 'The part of the sheet URL between /d/ and /edit. Share the sheet with the Google account that owns the script, as Editor.', 'shaban-forms-to-sheets' ); ?></p>
								</div>
								<div>
									<label><?php esc_html_e( 'Rename columns', 'shaban-forms-to-sheets' ); ?></label>
									<textarea rows="3" name="<?php echo esc_attr( $n ); ?>[rename]" placeholder="Name - First Name = First name&#10;email-1 = Email"><?php echo esc_textarea( $c['rename'] ); ?></textarea>
									<p class="description"><?php echo wp_kses_post( __( 'One per line: <code>field name = column title</code>.', 'shaban-forms-to-sheets' ) ); ?></p>
								</div>
								<div>
									<label><?php esc_html_e( 'Leave out fields', 'shaban-forms-to-sheets' ); ?></label>
									<input type="text" name="<?php echo esc_attr( $n ); ?>[omit]" value="<?php echo esc_attr( $c['omit'] ); ?>" placeholder="<?php esc_attr_e( 'Message, Terms', 'shaban-forms-to-sheets' ); ?>">
									<p class="description"><?php esc_html_e( 'Comma separated field names that should not go to the sheet.', 'shaban-forms-to-sheets' ); ?></p>
								</div>
							</div>
						</details>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Connections tab.
	 */
	private function tab_connections() {
		$conns = $this->get_connections();
		?>
		<div class="sfts-box">
			<h2><?php esc_html_e( 'Connections', 'shaban-forms-to-sheets' ); ?></h2>
			<p class="sfts-sub" style="margin:0"><?php esc_html_e( 'A connection links one form (or all forms) of a form plugin to your Google script. Not set up yet? Follow the steps in the Getting started tab.', 'shaban-forms-to-sheets' ); ?></p>
		</div>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'shaban_fts_save_connections' ); ?>
			<input type="hidden" name="action" value="shaban_fts_save_connections">
			<div id="sfts-empty" class="sfts-empty"<?php echo $conns ? ' style="display:none"' : ''; ?>>
				<span class="dashicons dashicons-admin-links"></span>
				<h3><?php esc_html_e( 'No connections yet', 'shaban-forms-to-sheets' ); ?></h3>
				<p><?php esc_html_e( 'Click "Add connection" to link your first form to Google Sheets.', 'shaban-forms-to-sheets' ); ?></p>
			</div>
			<div id="sfts-cards">
				<?php
				foreach ( $conns as $i => $c ) {
					$this->render_card( 'c' . $i, $c );
				}
				?>
			</div>
			<p>
				<button type="button" class="button" id="sfts-add"><?php esc_html_e( '+ Add connection', 'shaban-forms-to-sheets' ); ?></button>
				<?php submit_button( __( 'Save connections', 'shaban-forms-to-sheets' ), 'primary', 'submit', false ); ?>
			</p>
		</form>
		<template id="sfts-tpl"><?php $this->render_card( '__i__', $this->conn_defaults() ); ?></template>
		<?php
	}

	/**
	 * The Google Apps Script shown on the Google script tab.
	 *
	 * @return string
	 */
	private function script_code() {
		return <<<'APPSSCRIPT'
// Shaban Forms to Sheets - receiver script.
// Deploy once per Google account: Deploy > New deployment > Web app
// Execute as: Me   |   Who has access: Anyone
var SECRET = 'CHANGE_THIS_SECRET';

function doPost(e) {
  var lock = LockService.getScriptLock();
  try {
    lock.waitLock(20000);
    var body = JSON.parse(e.postData.contents);
    if (body.secret !== SECRET) return out('denied');

    var formName = String(body.form || 'Form').substring(0, 90);
    var fields = body.fields || {};

    // Find or create the sheet for this form
    var props = PropertiesService.getScriptProperties();
    var key = 'sheet:' + formName;
    var id = body.sheetId || props.getProperty(key);
    var ss;
    if (id) {
      ss = SpreadsheetApp.openById(id);
    } else {
      ss = SpreadsheetApp.create(formName + ' Submissions');
      props.setProperty(key, ss.getId());
    }
    var sheet = ss.getSheets()[0];

    // Headers are built automatically from the field names
    var lastCol = sheet.getLastColumn();
    var headers = lastCol ? sheet.getRange(1, 1, 1, lastCol).getValues()[0].map(String) : [];
    if (!headers.length || headers[0] === '') headers = ['Timestamp'];
    Object.keys(fields).forEach(function (name) {
      if (headers.indexOf(name) === -1) headers.push(name);
    });
    var headRange = sheet.getRange(1, 1, 1, headers.length);
    headRange.setNumberFormat('@').setValues([headers.map(safe)]).setFontWeight('bold').setHorizontalAlignment('left');

    // Add the row (stored as text so phone numbers keep leading zeros)
    var stamp = Utilities.formatDate(new Date(), Session.getScriptTimeZone(), 'yyyy-MM-dd HH:mm:ss');
    var row = headers.map(function (h) {
      return h === 'Timestamp' ? stamp : safe(fields[h]);
    });
    var range = sheet.getRange(sheet.getLastRow() + 1, 1, 1, headers.length);
    range.setNumberFormat('@').setValues([row]).setHorizontalAlignment('left');
    return out('ok');
  } catch (err) {
    return out('error: ' + err.message);
  } finally {
    try { lock.releaseLock(); } catch (x) {}
  }
}

// Stops values that start with = + - @ from running as spreadsheet formulas
function safe(v) {
  v = String(v == null ? '' : v);
  return /^[=+\-@]/.test(v) ? "'" + v : v;
}

function out(text) {
  return ContentService.createTextOutput(text);
}
APPSSCRIPT;
	}

	/**
	 * Google script tab.
	 */
	private function tab_script() {
		?>
		<div class="sfts-box">
			<h2><?php esc_html_e( 'Google script', 'shaban-forms-to-sheets' ); ?></h2>
			<p class="sfts-sub"><?php esc_html_e( 'Do this once for each Google account that will receive submissions.', 'shaban-forms-to-sheets' ); ?></p>
			<ol class="sfts-steps">
				<li><?php echo wp_kses_post( __( 'Click <strong>Generate secret</strong>. Copy the secret. You will paste it into your connection.', 'shaban-forms-to-sheets' ) ); ?></li>
				<li><?php echo wp_kses_post( __( 'Click <strong>Copy script</strong>.', 'shaban-forms-to-sheets' ) ); ?></li>
				<li><?php echo wp_kses_post( __( 'Open <a href="https://script.google.com" target="_blank" rel="noopener">script.google.com</a> &rarr; <em>New project</em>. Delete the sample code, paste this script and press Save.', 'shaban-forms-to-sheets' ) ); ?></li>
				<li><?php echo wp_kses_post( __( '<em>Deploy &rarr; New deployment &rarr; Web app</em>. <em>Execute as: Me</em>, <em>Who has access: Anyone</em>. Deploy, allow the permissions and copy the <em>Web app URL</em>.', 'shaban-forms-to-sheets' ) ); ?></li>
				<li><?php echo wp_kses_post( __( 'Go to the <em>Connections</em> tab and paste the URL and the secret.', 'shaban-forms-to-sheets' ) ); ?></li>
			</ol>
		</div>
		<div class="sfts-box">
			<div class="sfts-toolbar">
				<button type="button" class="button" id="sfts-gen"><?php esc_html_e( 'Generate secret', 'shaban-forms-to-sheets' ); ?></button>
				<input type="text" id="sfts-secret-out" class="regular-text" readonly placeholder="<?php esc_attr_e( 'Your secret appears here', 'shaban-forms-to-sheets' ); ?>">
				<button type="button" class="button button-primary" id="sfts-copy"><?php esc_html_e( 'Copy script', 'shaban-forms-to-sheets' ); ?></button>
			</div>
			<textarea id="sfts-script" class="code" readonly><?php echo esc_textarea( $this->script_code() ); ?></textarea>
			<p class="description"><?php echo wp_kses_post( __( 'If you change the script later, use Deploy &rarr; Manage deployments &rarr; pencil &rarr; New version &rarr; Deploy. The URL stays the same. Anyone with the Web app URL can call it, which is why the secret is required.', 'shaban-forms-to-sheets' ) ); ?></p>
		</div>
		<?php
	}

	/**
	 * Logs tab.
	 */
	private function tab_logs() {
		$logs   = $this->get_logs();
		$err    = get_option( self::OPT_ERR );
		$counts = $this->log_counts();
		?>
		<div class="sfts-box">
			<div class="sfts-row" style="padding-top:0">
				<div>
					<h2><?php esc_html_e( 'Send log', 'shaban-forms-to-sheets' ); ?></h2>
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: maximum number of log entries */
								__( 'The last %d sends. Form answers are kept here only while a send is waiting or has failed, so you can retry it. They are removed once the send succeeds.', 'shaban-forms-to-sheets' ),
								self::MAX_LOGS
							)
						);
						?>
					</p>
				</div>
				<?php if ( $logs ) : ?>
					<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=shaban_fts_clear_logs' ), 'shaban_fts_clear_logs' ) ); ?>"><?php esc_html_e( 'Clear logs', 'shaban-forms-to-sheets' ); ?></a>
				<?php endif; ?>
			</div>
			<span class="sfts-badge sent"><?php echo esc_html( sprintf( /* translators: %d: number of sends */ __( '%d sent', 'shaban-forms-to-sheets' ), $counts['sent'] ) ); ?></span>
			<span class="sfts-badge pending"><?php echo esc_html( sprintf( /* translators: %d: number of sends */ __( '%d waiting', 'shaban-forms-to-sheets' ), $counts['waiting'] ) ); ?></span>
			<span class="sfts-badge failed"><?php echo esc_html( sprintf( /* translators: %d: number of sends */ __( '%d failed', 'shaban-forms-to-sheets' ), $counts['failed'] ) ); ?></span>
			<?php if ( is_array( $err ) && ! empty( $err['msg'] ) ) : ?>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: date and time, 2: error message */
							__( 'Last form plugin error (%1$s): %2$s', 'shaban-forms-to-sheets' ),
							wp_date( 'Y-m-d H:i:s', (int) $err['time'] ),
							$err['msg']
						)
					);
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php if ( ! $logs ) : ?>
			<div class="sfts-empty">
				<span class="dashicons dashicons-list-view"></span>
				<h3><?php esc_html_e( 'Nothing sent yet', 'shaban-forms-to-sheets' ); ?></h3>
				<p><?php esc_html_e( 'Submit one of your forms and it will show up here.', 'shaban-forms-to-sheets' ); ?></p>
			</div>
		<?php else : ?>
			<div class="sfts-scroll">
				<table class="sfts-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Time', 'shaban-forms-to-sheets' ); ?></th>
							<th><?php esc_html_e( 'Connection', 'shaban-forms-to-sheets' ); ?></th>
							<th><?php esc_html_e( 'Form', 'shaban-forms-to-sheets' ); ?></th>
							<th><?php esc_html_e( 'Status', 'shaban-forms-to-sheets' ); ?></th>
							<th><?php esc_html_e( 'Details', 'shaban-forms-to-sheets' ); ?></th>
							<th></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $logs as $l ) : ?>
						<tr>
							<td><?php echo esc_html( wp_date( 'Y-m-d H:i:s', (int) $l['time'] ) ); ?></td>
							<td><?php echo esc_html( $l['label'] ); ?></td>
							<td><?php echo esc_html( $l['form'] ); ?></td>
							<td><span class="sfts-badge <?php echo esc_attr( $l['status'] ); ?>"><?php echo esc_html( $l['status'] ); ?></span></td>
							<td>
								<?php
								echo esc_html( $l['msg'] );
								if ( (int) $l['attempts'] > 1 ) {
									/* translators: %d: number of attempts */
									echo ' ' . esc_html( sprintf( __( '(tries: %d)', 'shaban-forms-to-sheets' ), (int) $l['attempts'] ) );
								}
								?>
							</td>
							<td>
								<?php if ( 'failed' === $l['status'] && ! empty( $l['payload'] ) ) : ?>
									<a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=shaban_fts_retry&log=' . $l['id'] ), 'shaban_fts_retry' ) ); ?>"><?php esc_html_e( 'Retry', 'shaban-forms-to-sheets' ); ?></a>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * Settings tab.
	 */
	private function tab_settings() {
		$s = $this->get_settings();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'shaban_fts_save_settings' ); ?>
			<input type="hidden" name="action" value="shaban_fts_save_settings">

			<div class="sfts-box">
				<h2><?php esc_html_e( 'How to send', 'shaban-forms-to-sheets' ); ?></h2>
				<div class="sfts-opts">
					<label class="sfts-opt">
						<input type="radio" name="mode" value="background" <?php checked( $s['mode'], 'background' ); ?>>
						<strong><?php esc_html_e( 'Background (recommended)', 'shaban-forms-to-sheets' ); ?></strong>
						<p><?php esc_html_e( 'The visitor is not kept waiting. The send runs right after, through WordPress cron, and is retried if Google is busy.', 'shaban-forms-to-sheets' ); ?></p>
					</label>
					<label class="sfts-opt">
						<input type="radio" name="mode" value="instant" <?php checked( $s['mode'], 'instant' ); ?>>
						<strong><?php esc_html_e( 'Instant', 'shaban-forms-to-sheets' ); ?></strong>
						<p><?php esc_html_e( 'Sends while the form is being submitted. It can add a second or two. Use it if your host has WordPress cron turned off.', 'shaban-forms-to-sheets' ); ?></p>
					</label>
				</div>
			</div>

			<div class="sfts-box">
				<h2><?php esc_html_e( 'Preferences', 'shaban-forms-to-sheets' ); ?></h2>
				<div class="sfts-row">
					<div>
						<strong><?php esc_html_e( 'Split combined fields into separate columns', 'shaban-forms-to-sheets' ); ?></strong>
						<p><?php esc_html_e( 'A Name field with first and last name gets one column for each part, such as "Name - First Name". Turn this off to keep them together in one column.', 'shaban-forms-to-sheets' ); ?></p>
					</div>
					<label class="sfts-switch"><input type="checkbox" name="split_fields" value="1" <?php checked( ! empty( $s['split_fields'] ) ); ?>><span class="sfts-slider"></span></label>
				</div>
				<div class="sfts-row">
					<div>
						<strong><?php esc_html_e( 'Email me when a send fails', 'shaban-forms-to-sheets' ); ?></strong>
						<p><?php esc_html_e( 'Sent after a send has failed for good. At most one email per hour, and it never contains form answers.', 'shaban-forms-to-sheets' ); ?></p>
						<input type="email" name="alert_email" class="regular-text" style="margin-top:8px" value="<?php echo esc_attr( $s['alert_email'] ); ?>">
					</div>
					<label class="sfts-switch"><input type="checkbox" name="alert" value="1" <?php checked( ! empty( $s['alert'] ) ); ?>><span class="sfts-slider"></span></label>
				</div>
				<div class="sfts-row">
					<div>
						<strong><?php esc_html_e( 'Delete data on uninstall', 'shaban-forms-to-sheets' ); ?></strong>
						<p><?php esc_html_e( 'Remove connections, secrets and logs when the plugin is deleted.', 'shaban-forms-to-sheets' ); ?></p>
					</div>
					<label class="sfts-switch"><input type="checkbox" name="delete_data" value="1" <?php checked( ! empty( $s['delete_data'] ) ); ?>><span class="sfts-slider"></span></label>
				</div>
			</div>
			<?php submit_button( __( 'Save settings', 'shaban-forms-to-sheets' ) ); ?>
		</form>
		<?php
	}
}

register_uninstall_hook( __FILE__, array( 'Shaban_FTS', 'uninstall' ) );
add_action( 'plugins_loaded', array( 'Shaban_FTS', 'instance' ) );
