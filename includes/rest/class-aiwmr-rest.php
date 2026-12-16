<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Admin-only REST boundary.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-aiwmr-rest-response.php';
require_once __DIR__ . '/class-aiwmr-rest-lookup-routes.php';

/**
 * Exposes admin-only scan and clean endpoints.
 */
final class Rest {
	use RestBatchRoutes;
	use RestLookupRoutes;

	/**
	 * Response presentation dependency.
	 *
	 * @var RestResponsePresenter
	 */
	private $response;
	/**
	 * Repository dependency.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Text service dependency.
	 *
	 * @var TextService
	 */
	private $text;

	/**
	 * Image service dependency.
	 *
	 * @var ImageService
	 */
	private $image;

	/**
	 * Batch service dependency.
	 *
	 * @var BatchService
	 */
	private $batch;

	/**
	 * Read-only status service.
	 *
	 * @var StatusService|null
	 */
	private $status;

	/**
	 * Wire dependencies.
	 *
	 * @param Repository         $repository Repository.
	 * @param TextService        $text       Text service.
	 * @param ImageService       $image      Image service.
	 * @param BatchService       $batch      Batch service.
	 * @param StatusService|null $status     Status service.
	 */
	public function __construct( $repository, $text, $image, $batch, $status = null ) {
		$this->repository = $repository;
		$this->text       = $text;
		$this->image      = $image;
		$this->batch      = $batch;
		$this->status     = $status;
		$this->response   = new RestResponsePresenter();
	}
	/**
	 * Register REST hooks.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the Free REST routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$permission = array( $this, 'permission' );
		register_rest_route(
			'aiwmr/v1',
			'/summary',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'summary' ),
				'permission_callback' => $permission,
			)
		);
		register_rest_route(
			'aiwmr/v1',
			'/scan',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'scan' ),
				'permission_callback' => $permission,
				'args'                => $this->object_args(),
			)
		);
		register_rest_route(
			'aiwmr/v1',
			'/object/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'object_status' ),
				'permission_callback' => array( $this, 'object_read_permission' ),
				'args'                => $this->object_args(),
			)
		);
		register_rest_route(
			'aiwmr/v1',
			'/object/history',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'object_history' ),
				'permission_callback' => array( $this, 'object_read_permission' ),
				'args'                => $this->object_args(),
			)
		);
		register_rest_route(
			'aiwmr/v1',
			'/clean',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'clean' ),
				'permission_callback' => $permission,
				'args'                => $this->object_args() + array(
					'mode' => array(
						'required'          => false,
						'default'           => 'ai-only',
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => array( Validator::class, 'mode' ),
					),
				),
			)
		);
		register_rest_route(
			'aiwmr/v1',
			'/rollback',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rollback' ),
				'permission_callback' => $permission,
				'args'                => array(
					'operation_id' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'force'        => array(
						'required'          => false,
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
					),
				),
			)
		);
		register_rest_route(
			'aiwmr/v1',
			'/batch/recent',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'batch_recent' ),
				'permission_callback' => $permission,
			)
		);
		register_rest_route(
			'aiwmr/v1',
			'/batch/start',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'batch_start' ),
				'permission_callback' => $permission,
				'args'                => array(
					'kind' => array(
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
		register_rest_route(
			'aiwmr/v1',
			'/batch/step',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'batch_step' ),
				'permission_callback' => array( $this, 'batch_run_permission' ),
				'args'                => array(
					'run_id' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'limit'  => array(
						'required'          => false,
						'default'           => 10,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
		register_rest_route(
			'aiwmr/v1',
			'/batch/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'batch_status' ),
				'permission_callback' => array( $this, 'batch_run_permission' ),
				'args'                => array(
					'run_id' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
		register_rest_route(
			'aiwmr/v1',
			'/batch/report',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'batch_report' ),
				'permission_callback' => array( $this, 'batch_run_permission' ),
				'args'                => array(
					'run_id' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
		$this->register_lookup_routes( $permission );
	}

	/**
	 * Require administrator access, and object access for object routes.
	 *
	 * @param WP_REST_Request|null $request Request.
	 * @return true|WP_Error
	 */
	public function permission( $request = null ) {
		$administrator = Validator::administrator();
		if ( is_wp_error( $administrator ) || ! $request instanceof WP_REST_Request ) {
			return $administrator;
		}

		$route = method_exists( $request, 'get_route' ) ? $request->get_route() : '';
		if ( false !== strpos( $route, '/batch/step' ) || false !== strpos( $route, '/batch/status' ) ) {
			return $this->batch_run_permission( $request );
		}
		if ( false !== strpos( $route, '/scan' ) || false !== strpos( $route, '/clean' ) || false !== strpos( $route, '/object/' ) ) {
			return Validator::object_permission( $this->request_param( $request, 'type' ), $this->request_param( $request, 'object_id' ) );
		}

		if ( false !== strpos( $route, '/rollback' ) ) {
			return $this->rollback_permission( $this->request_param( $request, 'operation_id' ) );
		}

		return true;
	}

	/**
	 * Require access to one object for a read-only status/history request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function object_read_permission( WP_REST_Request $request ) {
		return Validator::object_permission( $this->request_param( $request, 'type' ), $this->request_param( $request, 'object_id' ) );
	}

	/**
	 * Return plugin summary data.
	 *
	 * @return WP_REST_Response
	 */
	public function summary() {
		return rest_ensure_response(
			array(
				'version'        => AIWMR_VERSION,
				'schema_version' => get_option( 'aiwmr_schema_version', 0 ),
				'free_features'  => array( 'local_scan', 'local_clean', 'manual_batch', 'rollback' ),
			)
		);
	}

	/**
	 * Return the current status without starting a scan.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function object_status( WP_REST_Request $request ) {
		$object = $this->validated_object( $request );
		if ( is_wp_error( $object ) ) {
			return $object;
		}
		if ( ! $this->status || ! method_exists( $this->status, 'for_object' ) ) {
			return new \WP_Error( 'aiwmr_status_unavailable', __( 'The object status service is unavailable.', 'wta-ai-watermark-remover' ), array( 'status' => 503 ) );
		}

		$result = $this->status->for_object( $this->request_param( $request, 'type' ), $this->request_param( $request, 'object_id' ) );
		return rest_ensure_response( is_wp_error( $result ) ? $result : $this->response->status( $result ) );
	}

	/**
	 * Return stored result and operation history without scanning.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function object_history( WP_REST_Request $request ) {
		$object = $this->validated_object( $request );
		if ( is_wp_error( $object ) ) {
			return $object;
		}
		$type       = sanitize_key( $this->request_param( $request, 'type' ) );
		$object_id  = absint( $this->request_param( $request, 'object_id' ) );
		$latest     = method_exists( $this->repository, 'latest_result' ) ? $this->repository->latest_result( $type, $object_id ) : null;
		$operations = method_exists( $this->repository, 'operations_for_object' ) ? $this->repository->operations_for_object( $type, $object_id, 10 ) : array();
		$runs       = method_exists( $this->repository, 'recent_runs_for_actor' ) ? $this->repository->recent_runs_for_actor( get_current_user_id(), 10 ) : array();
		if ( is_wp_error( $latest ) || is_wp_error( $operations ) || is_wp_error( $runs ) ) {
			return new \WP_Error( 'aiwmr_history_unavailable', __( 'The scan history could not be loaded.', 'wta-ai-watermark-remover' ), array( 'status' => 500 ) );
		}

		return rest_ensure_response(
			array(
				'object_type'   => $type,
				'object_id'     => $object_id,
				'latest_result' => is_array( $latest ) ? $this->response->result( $latest, $type, $object_id ) : null,
				'operations'    => array_map( array( $this->response, 'operation' ), is_array( $operations ) ? $operations : array() ),
				'recent_runs'   => array_map( array( $this->response, 'run' ), is_array( $runs ) ? $runs : array() ),
			)
		);
	}

	/**
	 * Scan one object.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function scan( WP_REST_Request $request ) {
		$object = $this->validated_object( $request );
		if ( is_wp_error( $object ) ) {
			return $object;
		}
		return rest_ensure_response( 'image' === $request['type'] ? $this->image->inspect( $request['object_id'] ) : $this->text->inspect( $request['object_id'] ) );
	}

	/**
	 * Clean one object.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function clean( WP_REST_Request $request ) {
		$object = $this->validated_object( $request );
		if ( is_wp_error( $object ) ) {
			return $object;
		}
		$result = 'image' === $request['type'] ? $this->image->clean( $request['object_id'], get_current_user_id(), $request['mode'] ) : $this->text->clean( $request['object_id'], get_current_user_id() );
		return rest_ensure_response( $result );
	}

	/**
	 * Roll back one operation.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function rollback( WP_REST_Request $request ) {
		$operation = $this->repository->get_operation( $request['operation_id'] );
		if ( ! $operation ) {
			return new \WP_Error( 'aiwmr_operation_missing', __( 'The operation was not found.', 'wta-ai-watermark-remover' ), array( 'status' => 404 ) );
		}
		$result = 'image' === $operation['object_type'] ? $this->image->rollback( $request['operation_id'], (bool) $request['force'] ) : $this->text->rollback( $request['operation_id'], (bool) $request['force'] );
		return rest_ensure_response( $result );
	}

	/**
	 * Shared object argument schema.
	 *
	 * @return array
	 */
	private function object_args() {
		return array(
			'type'      => array(
				'required'          => true,
				'sanitize_callback' => 'sanitize_key',
			),
			'object_id' => array(
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
		);
	}

	/**
	 * Validate the request object.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_Post|WP_Error
	 */
	private function validated_object( WP_REST_Request $request ) {
		return Validator::object( $request['type'], $request['object_id'] );
	}

	/**
	 * Resolve one request parameter across WordPress and small test doubles.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $key     Parameter key.
	 * @return mixed
	 */
	private function request_param( WP_REST_Request $request, $key ) {
		if ( method_exists( $request, 'get_param' ) ) {
			return $request->get_param( $key );
		}
		return isset( $request[ $key ] ) ? $request[ $key ] : null;
	}

	/**
	 * Validate a rollback request against its object owner.
	 *
	 * @param int $operation_id Operation ID.
	 * @return true|WP_Error
	 */
	private function rollback_permission( $operation_id ) {
		$operation = method_exists( $this->repository, 'get_operation' ) ? $this->repository->get_operation( absint( $operation_id ) ) : null;
		if ( ! $operation ) {
			return new \WP_Error( 'aiwmr_operation_missing', __( 'The operation was not found.', 'wta-ai-watermark-remover' ), array( 'status' => 404 ) );
		}
		return Validator::object_permission( $operation['object_type'] ?? '', $operation['object_id'] ?? 0 );
	}
}
