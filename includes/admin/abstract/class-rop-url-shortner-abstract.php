<?php
/**
 * The file that defines the abstract class inherited by all shortners
 *
 * A class that is used to define the shortners class and utility methods.
 *
 * @link       https://themeisle.com/
 * @since      8.0.0
 *
 * @package    Rop
 * @subpackage Rop/includes/admin/abstract
 */

/**
 * Class Rop_Url_Shortner_Abstract
 *
 * @phpstan-type RopShortenerOptions array{method?: non-empty-string, json?: bool, ...}
 *
 * @since   8.0.0
 * @link    https://themeisle.com/
 */
abstract class Rop_Url_Shortner_Abstract {


	/**
	 * Stores the service name in slug format.
	 *
	 * @since   8.0.0
	 * @access  protected
	 * @var     non-empty-string $service_name The service name in slug format.
	 */
	protected $service_name;

	/**
	 * The array with the credentials for auth-ing the service.
	 *
	 * @since   8.0.0
	 * @access  protected
	 * @var     array<string, mixed> $credentials The credentials array used for auth.
	 */
	protected $credentials;

	/**
	 * Stores an instance of Rop_Shortners_Model
	 *
	 * @since   8.0.0
	 * @access  protected
	 * @var     Rop_Shortners_Model $model An instance of the model.
	 */
	protected $model;

	/**
	 * Holds the Rop_Exception_Handler
	 *
	 * @since   8.0.0
	 * @access  protected
	 * @var     Rop_Exception_Handler $error The exception handler.
	 */
	protected $error;

	/**
	 * Rop_Services_Abstract constructor.
	 *
	 * @since   8.0.0
	 * @access  public
	 */
	public function __construct() {
		$this->error = new Rop_Exception_Handler();
		$this->init();
		$this->model = new Rop_Shortners_Model( $this->service_name, $this->credentials );
	}

	/**
	 * Method to inject functionality into constructor.
	 *
	 * @since   8.0.0
	 * @access  public
	 * @return void
	 */
	public abstract function init();

	/**
	 * Notify a save credentials action.
	 *
	 * @since   ?
	 * @access  public
	 * @template T
	 * @param   T $credentials The saved credentials.
	 * @return T
	 */
	public function save( $credentials ) {
		return $credentials;
	}

	/**
	 * Method to filter credentials before processing them.
	 *
	 * @since   ?
	 * @access  public
	 * @param   array<string, mixed> $credentials The credentials to filter.
	 * @return array<string, mixed>
	 */
	public function filter_credentials( $credentials ) {
		return $credentials;
	}

	/**
	 * Returns the stored credentials from DB.
	 *
	 * @since   8.0.0
	 * @access  public
	 * @param   bool $use_filter Whether to pass the credentials through filter_credentials().
	 * @return array<string, mixed>
	 */
	public function get_credentials( $use_filter = false ) {
		if ( $use_filter ) {
			return $this->filter_credentials( $this->model->credentials() );
		}
		return $this->model->credentials();
	}

	/**
	 * Updates the credentials in DB.
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @param   array<string, mixed> $credentials An array of credentials to save.
	 *
	 * @return array<string, mixed>
	 */
	public function set_credentials( $credentials ) {
		$this->save( $this->model->save( $credentials ) );
		$this->credentials = $this->get_credentials( true );
		return $this->credentials;
	}

	/**
	 * Method to retrieve the shorten url from the API call.
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @param   string $url The url to shorten.
	 *
	 * @return string
	 */
	public abstract function shorten_url( $url );

	/**
	 * Utility method to generate a salt string.
	 *
	 * @codeCoverageIgnore
	 *
	 * @since   8.0.0
	 * @access  protected
	 * @return non-empty-string
	 */
	protected function getSalt() {
		$charset       = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789/\\][{}\'";:?.>,<!@#$%^&*()-_=+|';
		$randStringLen = 64;

		$randString = '';
		for ( $i = 0; $i < $randStringLen; $i ++ ) {
			$randString .= $charset[ mt_rand( 0, strlen( $charset ) - 1 ) ];
		}

		return $randString;
	}

	/**
	 * Method to call a shortner API.
	 *
	 * @codeCoverageIgnore
	 *
	 * @since   8.0.0
	 * @access  public
	 *
	 * @param   string                     $url     The URL to shorten.
	 * @param   RopShortenerOptions        $props   cURL props.
	 * @param   array<string, mixed>       $params  Params to be passed to API.
	 * @param   array<string, string>|null $headers Additional headers if needed.
	 *
	 * @return array{response: mixed, error: int|false|null}
	 */
	final public function callAPI( $url, $props = array(), $params = array(), $headers = array() ) {
		$body  = null;
		$error = null;

		$conn = curl_init( $this->build_url( $url, $props, $params ) );
		curl_setopt( $conn, CURLOPT_SSL_VERIFYPEER, false );
		curl_setopt( $conn, CURLOPT_FRESH_CONNECT, true );
		curl_setopt( $conn, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $conn, CURLOPT_FOLLOWLOCATION, true );
		curl_setopt( $conn, CURLOPT_HEADER, false );
		curl_setopt( $conn, CURLOPT_NOSIGNAL, true );

		if ( $headers ) {
			curl_setopt( $conn, CURLOPT_HTTPHEADER, $this->build_headers( $headers ) );
		}
		if ( $props && isset( $props['method'] ) ) {
			if ( in_array( $props['method'], array( 'post', 'put' ) ) ) {
				curl_setopt( $conn, CURLOPT_POSTFIELDS, $params );
			}
			if ( $props['method'] === 'json' ) {
				curl_setopt( $conn, CURLOPT_POSTFIELDS, json_encode( $params ) );
			}
			if ( ! in_array( $props['method'], array( 'get', 'post', 'json' ) ) ) {
				curl_setopt( $conn, CURLOPT_CUSTOMREQUEST, strtoupper( $props['method'] ) );
			}
		}
		try {
			$body  = curl_exec( $conn );
			$error = curl_getinfo( $conn, CURLINFO_HTTP_CODE );
		} catch ( Exception $e ) {
			$this->error->throw_exception( 'Error', 'Exception ' . $e->getMessage() );
		}

		curl_close( $conn );
		if ( $props && isset( $props['json'] ) && $props['json'] ) {
			$body = json_decode( $body, true );
		}
		$array = array(
			'response' => $body,
			'error'    => $error,
		);

		return $array;
	}

	/**
	 * Utility method to build the request url for cURL.
	 *
	 * @since   8.0.0
	 * @access  private
	 *
	 * @param   string               $url    The URL to shorten.
	 * @param   RopShortenerOptions  $props  cURL props.
	 * @param   array<string, mixed> $params Params to be appended to URL.
	 *
	 * @return string
	 */
	private function build_url( $url, $props, $params ) {
		if ( $props && isset( $props['method'] ) && $props['method'] === 'get' ) {
			$params = array_map(
				function ( $value ) {
						return urlencode( $value );
				},
				$params
			);
			$url    = add_query_arg( $params, $url );
		}

		return $url;
	}

	/**
	 * Utility method to build the headers.
	 *
	 * @since   8.0.0
	 * @access  private
	 *
	 * @param array<string, string> $headers The headers to be added to cURL.
	 *
	 * @return list<string>
	 */
	private function build_headers( $headers ) {
		$header = array();
		foreach ( $headers as $key => $val ) {
			$header[] = "$key: $val";
		}

		return $header;
	}
}
