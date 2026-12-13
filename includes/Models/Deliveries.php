<?php

/**
 * Class Deliveries
 *
 * Represents the Deliveries model for Streamery Forms.
 *
 * @package StreameryForms\Models
 * @since 1.1.0
 */

namespace StreameryForms\Models;

use Prappo\WpEloquent\Database\Eloquent\Model;
use StreameryForms\Delivery\RetryPolicy;

defined( 'ABSPATH' ) || exit;

/**
 * Class Deliveries
 *
 * One delivery of an entry to a provider feed. Date columns hold UTC values.
 *
 * @package StreameryForms\Models
 */
class Deliveries extends Model {


	/**
	 * Delivery is waiting for its (next) attempt.
	 */
	public const STATUS_PENDING = 'pending';

	/**
	 * A worker has claimed the delivery and is sending it.
	 */
	public const STATUS_RUNNING = 'running';

	/**
	 * Delivered successfully.
	 */
	public const STATUS_SUCCESS = 'success';

	/**
	 * Failed for good (final error or no attempts left).
	 */
	public const STATUS_FAILED = 'failed';

	/**
	 * Not sent on purpose, e.g. conditional logic not met (see skip_reason).
	 */
	public const STATUS_SKIPPED = 'skipped';

	/**
	 * Not sent because the feed was deleted or deactivated.
	 */
	public const STATUS_CANCELLED = 'cancelled';

	/**
	 * The table associated with the model.
	 *
	 * @var string
	 */
	protected $table = 'streamery_forms_deliveries';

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
		'entry_id',
		'feed_id',
		'provider_type',
		'action_type',
		'feed_name',
		'status',
		'skip_reason',
		'dispatch',
		'attempts',
		'max_attempts',
		'next_attempt_at',
		'locked_at',
		'last_code',
		'last_error',
		'context',
		'date_created',
		'date_completed',
	);

	/**
	 * The attributes that should be cast.
	 *
	 * @var array
	 */
	protected $casts = array(
		'entry_id'     => 'integer',
		'feed_id'      => 'integer',
		'attempts'     => 'integer',
		'max_attempts' => 'integer',
		'context'      => 'array',
	);

	/**
	 * Sets max_attempts from RetryPolicy (and its filter
	 * streamery-forms/delivery/max_attempts) when a delivery is created
	 * without an explicit value.
	 *
	 * @return void
	 */
	protected static function booted() {
		static::creating(
			function ( $delivery ) {
				if ( empty( $delivery->max_attempts ) ) {
					$delivery->max_attempts = RetryPolicy::max_attempts( (string) $delivery->provider_type );
				}
			}
		);
	}

	/**
	 * Attempts of this delivery, oldest first.
	 *
	 * @return \Prappo\WpEloquent\Database\Eloquent\Relations\HasMany
	 */
	public function attempts_log() {
		return $this->hasMany( DeliveryAttempts::class, 'delivery_id' )->orderBy( 'attempt', 'ASC' );
	}
}
