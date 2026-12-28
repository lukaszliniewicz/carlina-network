<?php
/** The run overview's SQL fragments are null-safe over the LEFT JOIN, proven on SQLite. */
declare(strict_types=1);
define( 'ABSPATH', dirname( __DIR__ ) . '/' );

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-review-provider.php';

$assertions = 0;
function null_assert( bool $condition, string $message ): void {
    global $assertions;
    $assertions++;
    if ( ! $condition ) throw new RuntimeException( $message );
}
$condition = new ReflectionMethod( IARF_Translation_Review_Provider::class, 'run_condition' );
$condition->setAccessible( true );
$exclusion = new ReflectionMethod( IARF_Translation_Review_Provider::class, 'run_exclusion_sql' );
$exclusion->setAccessible( true );

$fragments = [
    'missing' => (string) $condition->invoke( null, 'missing', 't.digest' ),
    'source_changed' => (string) $condition->invoke( null, 'source_changed', 't.digest' ),
    'unchecked' => (string) $condition->invoke( null, 'unchecked', 't.digest' ),
    'excluded' => 'NOT ( ' . (string) $exclusion->invoke( null ) . ' )',
];
foreach ( $fragments as $name => $fragment ) {
    $fragments[ $name ] = str_replace( 'v.machine_check', 't.v_machine_check', str_replace( '<=>', 'IS', $fragment ) );
}

$db = new PDO( 'sqlite::memory:' );
$db->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
$db->exec( 'CREATE TABLE t (id INTEGER, live_mode TEXT, working_written_as TEXT, working_status TEXT, has_draft INTEGER, live_source_digest TEXT, working_source_digest TEXT, v_machine_check TEXT, digest TEXT)' );
$rows = [
    // id, live_mode, working_written_as, working_status, has_draft, live_digest, working_digest, machine_check, digest
    [ 1, null, null, null, null, null, null, null, 'd1' ],                    // no translation row at all
    [ 2, null, 'person', 'draft', 1, null, 'd2', null, 'd2' ],                // person's working text
    [ 3, null, 'model', 'draft', 1, null, 'd3', null, 'd3' ],                 // model draft, current
    [ 4, null, 'model', 'draft', 1, null, 'old', null, 'd4' ],                // model draft, English changed
    [ 5, 'model', null, null, 0, 'd5', null, null, 'd5' ],                    // live model, unchecked, current
    [ 6, 'model', null, null, 0, 'd6', null, '{"note":"x"}', 'd6' ],          // live model, already checked
    [ 7, 'model', null, null, 0, 'old', null, null, 'd7' ],                   // live model, English changed
    [ 8, null, 'model', 'in_review', 1, null, 'd8', null, 'd8' ],             // awaiting review
    [ 9, 'review', null, null, 0, 'd9', null, null, 'd9' ],                   // person's live text
];
$stmt = $db->prepare( 'INSERT INTO t VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)' );
foreach ( $rows as $row ) $stmt->execute( $row );

$matches = static function ( string $fragment ) use ( $db ): array {
    $ids = [];
    foreach ( $db->query( 'SELECT id FROM t WHERE ' . $fragment . ' ORDER BY id' ) as $row ) $ids[] = (int) $row['id'];
    return $ids;
};

null_assert( [ 1, 2 ] === $matches( $fragments['missing'] ), 'missing is null-safe and counts the row-less post: ' . json_encode( $matches( $fragments['missing'] ) ) );
null_assert( [ 4, 7 ] === $matches( $fragments['source_changed'] ), 'source_changed finds the changed draft and live text: ' . json_encode( $matches( $fragments['source_changed'] ) ) );
null_assert( [ 3, 5, 8 ] === $matches( $fragments['unchecked'] ), 'unchecked requires the current digest on the candidate: ' . json_encode( $matches( $fragments['unchecked'] ) ) );
null_assert( [ 2, 8 ] === $matches( $fragments['excluded'] ), 'the overview exclusion drops person and awaiting-review working texts only: ' . json_encode( $matches( $fragments['excluded'] ) ) );

echo "Run overview null-safety tests passed ({$assertions} assertions).\n";
