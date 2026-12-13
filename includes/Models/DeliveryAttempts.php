<?php

/**
 * Class DeliveryAttempts
 *
 * Represents the DeliveryAttempts model for Streamery Forms.
 *
 * @package StreameryForms\Models
 * @since 1.1.0
 */

namespace StreameryForms\Models;

use Prappo\WpEloquent\Database\Eloquent\Model;

defined( 'ABSPATH' ) || exit;

/**
 * Class DeliveryAttempts
 *
 * One attempt of a delivery with the request sent and the response received.
 *
 * @package StreameryForms\Models
 */
class DeliveryAttempts extends Model {


	/**
	 * The table associated with the model.
	 *
	 * @var string
	 */
	protected $table = 'streamery_forms_delivery_attempts';

	/**
	 * The primary key for the model.
	 *
	 * @var string
	 */
	protected $primaryKey = 'id'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- Eloquent property.

	/**
	 * Indicates if the model should be timestamped.
	 *
	 * @var bool
	 */
	public $timestamps = false;

	/**
	 * The attributes that are mass assignable.
	 *
	 * @var array
	 */
	protected $fillable = array(
		'delivery_id',
		'attempt',
		'dispatch',
		'started_at',
		'duration_ms',
		'success',
		'retryable',
		'code',
		'error',
		'request',
		'response',
	);

	/**
	 * The attributes that should be cast.
	 *
	 * @var array
	 */
	protected $casts = array(
		'delivery_id' => 'integer',
		'attempt'     => 'integer',
		'duration_ms' => 'integer',
		'success'     => 'boolean',
		'retryable'   => 'boolean',
		'request'     => 'array',
		'response'    => 'array',
	);
}
