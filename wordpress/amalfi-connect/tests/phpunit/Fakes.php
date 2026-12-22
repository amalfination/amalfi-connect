<?php
use AmalfiConnect\Http_TransportInterface;
use AmalfiConnect\State_StoreInterface;

final class Fake_Transport implements Http_TransportInterface {
	/** @var array<int,array{method:string,url:string,headers:array,body:string}> */
	public array $sent = array();
	/** @var array<int,array> queued answers */
	public array $queue = array();

	/** Queue an answer computed from the request just sent: fn(array $request): array{status,json}. */
	public function reply_with( callable $fn ): self {
		$this->queue[] = $fn;
		return $this;
	}

	public function reply( int $status, $json = null ): self {
		$this->queue[] = array( 'status' => $status, 'body' => null === $json ? '' : json_encode( $json ), 'retry_after' => null );
		return $this;
	}

	public function request( string $method, string $url, array $headers, string $body ): array {
		$this->sent[] = compact( 'method', 'url', 'headers', 'body' );
		$next = array_shift( $this->queue );
		if ( is_callable( $next ) ) {
			$a = $next( end( $this->sent ) );
			return array( 'status' => $a['status'], 'body' => json_encode( $a['json'] ), 'retry_after' => null );
		}
		return $next ?? array( 'status' => 0, 'body' => '', 'retry_after' => null );
	}
}

final class Memory_Store implements State_StoreInterface {
	public array $state = array();
	public function load(): array { return $this->state; }
	public function save( array $state ): void { $this->state = $state; }
	public function clear(): void { $this->state = array(); }
}

final class Fake_Civi_Api implements \AmalfiConnect\Civi_ApiInterface {
	public bool $ready = true;
	/** @var array<int,string> every call as "v3 Entity.action" / "v4 Entity.action" */
	public array $calls = array();
	/** @var array<int,array> */
	public array $v3params = array();
	/** @var array<string,array> last params per "Entity.action" for v4 */
	public array $v4params = array();
	/** Extension.get answers, consumed in order; the last one repeats. */
	public array $get_answers = array();
	public array $throw = array(); // "v3 Extension.refresh" => true
	public bool $v4_get_throws = false;
	/** What Setting.get returns: name => value. */
	public array $settings = array();
	public bool $setting_get_throws = false;

	public ?int $job_epoch = null;
	public bool $job_epoch_throws = false;

	public function job_last_run_epoch( string $api_entity, string $api_action ): ?int {
		$this->calls[] = 'sql job_last_run_epoch';
		if ( $this->job_epoch_throws ) {
			throw new \RuntimeException( 'boom' );
		}
		return $this->job_epoch;
	}

	public function ready(): bool {
		return $this->ready;
	}

	public function v4( string $entity, string $action, array $params = array() ): array {
		$this->calls[] = "v4 $entity.$action";
		$this->v4params[ "$entity.$action" ] = $params;
		if ( ! empty( $this->throw[ "v4 $entity.$action" ] ) ) {
			throw new \RuntimeException( 'boom' );
		}
		if ( 'Setting' === $entity && 'set' === $action ) {
			return array();
		}
		if ( $this->v4_get_throws ) {
			throw new \RuntimeException( 'boom' );
		}
		if ( 'Setting' === $entity && 'get' === $action ) {
			if ( $this->setting_get_throws ) {
				throw new \RuntimeException( 'boom' );
			}
			$rows = array();
			foreach ( $this->settings as $name => $value ) {
				$rows[] = array( 'name' => $name, 'value' => $value );
			}
			return $rows;
		}
		if ( 'Extension' === $entity && 'get' === $action ) {
			$a = count( $this->get_answers ) > 1 ? array_shift( $this->get_answers ) : ( $this->get_answers[0] ?? array() );
			return $a;
		}
		throw new \RuntimeException( 'NotImplementedException' );
	}

	public function v3( string $entity, string $action, array $params = array() ): array {
		$this->calls[] = "v3 $entity.$action";
		$this->v3params[ "$entity.$action" ] = $params;
		if ( ! empty( $this->throw[ "v3 $entity.$action" ] ) ) {
			throw new \RuntimeException( 'boom' );
		}
		return array( 'is_error' => 0 );
	}
}

/** Built by cyan. Rows in memory, shared by every queue made on it (like options shared by requests). */
final class Memory_Row_Store implements \AmalfiConnect\Row_StoreInterface {
	public array $rows = array();
	public function all(): array { return $this->rows; }
	public function add( string $key, array $row ): void {
		if ( ! array_key_exists( $key, $this->rows ) ) {
			$this->rows[ $key ] = $row;
		}
	}
	public function put( string $key, array $row ): void { $this->rows[ $key ] = $row; }
	public function delete( string $key ): void { unset( $this->rows[ $key ] ); }
}
