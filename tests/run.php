<?php
/**
 * Dependency-free test runner.
 *
 * Usage:
 *   php tests/run.php            run every tests/*Test.php
 *   php tests/run.php Schedule   run only tests whose "Class::method" contains "Schedule"
 *
 * A test file either defines one or more classes extending WPSCB_TestCase, or returns an
 * instance / class name of one. Exit code: 0 = all passed, 1 = failures, errors or no tests.
 *
 * @package SocialChatButtons\Tests
 */

if ( PHP_SAPI !== 'cli' ) {
	exit;
}

require __DIR__ . '/bootstrap.php';

set_error_handler(
	static function ( $severity, $message, $file, $line ) {
		if ( ! ( error_reporting() & $severity ) ) {
			return false;
		}
		throw new ErrorException( $message, 0, $severity, $file, $line );
	}
);

$filter = isset( $argv[1] ) ? (string) $argv[1] : '';
$files  = glob( __DIR__ . '/*Test.php' );
sort( $files );

$classes = array();
foreach ( $files as $file ) {
	$before   = get_declared_classes();
	$returned = require $file;
	$found    = array_diff( get_declared_classes(), $before );

	if ( is_object( $returned ) ) {
		$found[] = get_class( $returned );
	} elseif ( is_string( $returned ) && class_exists( $returned ) ) {
		$found[] = $returned;
	}

	foreach ( array_unique( $found ) as $class ) {
		$ref = new ReflectionClass( $class );
		if ( $ref->isSubclassOf( 'WPSCB_TestCase' ) && ! $ref->isAbstract() ) {
			$classes[ $class ] = array( $ref, basename( $file ) );
		}
	}
}

$tests    = 0;
$failures = array();
$errors   = array();
$started  = microtime( true );

foreach ( $classes as $class => $info ) {
	list( $ref, $file ) = $info;
	$label_class        = $ref->isAnonymous() ? $file : $class;

	foreach ( $ref->getMethods( ReflectionMethod::IS_PUBLIC ) as $method ) {
		$name = $method->getName();
		if ( 0 !== strpos( $name, 'test' ) || $method->isStatic() || 'WPSCB_TestCase' === $method->getDeclaringClass()->getName() ) {
			continue;
		}
		$label = $label_class . '::' . $name;
		if ( '' !== $filter && false === stripos( $label, $filter ) ) {
			continue;
		}

		++$tests;
		$case = $ref->newInstance();
		try {
			$case->setUp();
			try {
				$case->$name();
			} finally {
				$case->tearDown();
			}
			echo '.';
		} catch ( WPSCB_AssertionFailed $e ) {
			echo 'F';
			$failures[] = array( $label, $e );
		} catch ( Throwable $e ) {
			echo 'E';
			$errors[] = array( $label, $e );
		}
		$GLOBALS['wpscb_test_now'] = null;
	}
}

$elapsed = round( microtime( true ) - $started, 3 );
echo "\n\n";

$report = static function ( $title, array $items ) {
	if ( ! $items ) {
		return;
	}
	echo $title . ":\n\n";
	foreach ( $items as $i => $item ) {
		list( $label, $e ) = $item;
		$where = '';
		foreach ( $e->getTrace() as $frame ) {
			if ( isset( $frame['file'] ) && __FILE__ !== $frame['file'] && __DIR__ . DIRECTORY_SEPARATOR . 'bootstrap.php' !== $frame['file'] ) {
				$where = $frame['file'] . ':' . $frame['line'];
				break;
			}
		}
		if ( '' === $where || ! ( $e instanceof WPSCB_AssertionFailed ) ) {
			$where = $e->getFile() . ':' . $e->getLine();
		}
		$type = $e instanceof WPSCB_AssertionFailed ? '' : get_class( $e ) . ': ';
		printf( "%d) %s\n  %s%s\n  at %s\n\n", $i + 1, $label, $type, $e->getMessage(), $where );
	}
};
$report( 'Failures', $failures );
$report( 'Errors', $errors );

printf( "PHP %s, %d test file(s), %.3fs\n", PHP_VERSION, count( $files ), $elapsed );

if ( 0 === $tests ) {
	echo "No tests found.\n";
	exit( 1 );
}
if ( $failures || $errors ) {
	printf(
		"FAILURES! Tests: %d, Assertions: %d, Failures: %d, Errors: %d.\n",
		$tests,
		WPSCB_TestCase::$assertions,
		count( $failures ),
		count( $errors )
	);
	exit( 1 );
}
printf( "OK (%d tests, %d assertions)\n", $tests, WPSCB_TestCase::$assertions );
exit( 0 );
