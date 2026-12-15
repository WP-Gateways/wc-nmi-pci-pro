<?php
namespace WCNMI\Tests\Fakes;

/**
 * The $wpdb calls the charge lock makes, on an in-memory options table with a unique option name.
 */
class FakeWpdb {

	public $options = 'wp_options';

	public $rows_affected = 0;

	/**
	 * option_name => option_value.
	 *
	 * @var array
	 */
	public $rows = array();

	public function prepare( $query, ...$args ) {
		$args = array_map( function ( $arg ) {
			return "'" . addslashes( (string) $arg ) . "'";
		}, $args );
		return vsprintf( str_replace( '%s', '%s', $query ), $args );
	}

	public function query( $query ) {
		$this->rows_affected = 0;
		if ( preg_match( "/^INSERT IGNORE INTO wp_options \(option_name, option_value, autoload\) VALUES \('(.*?)', '(.*?)', 'no'\)$/", $query, $m ) ) {
			if ( ! array_key_exists( $m[1], $this->rows ) ) {
				$this->rows[ $m[1] ] = $m[2];
				$this->rows_affected = 1;
			}
			return $this->rows_affected;
		}
		throw new \RuntimeException( "Unexpected query: $query" );
	}

	public function get_var( $query ) {
		if ( preg_match( "/^SELECT option_value FROM wp_options WHERE option_name = '(.*?)'$/", $query, $m ) ) {
			return $this->rows[ $m[1] ] ?? null;
		}
		throw new \RuntimeException( "Unexpected query: $query" );
	}

	public function delete( $table, $where ) {
		$name = $where['option_name'];
		if ( 'wp_options' !== $table || ! array_key_exists( $name, $this->rows ) ) {
			return 0;
		}
		if ( isset( $where['option_value'] ) && (string) $this->rows[ $name ] !== (string) $where['option_value'] ) {
			return 0;
		}
		unset( $this->rows[ $name ] );
		return 1;
	}
}
