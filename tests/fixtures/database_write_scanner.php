<?php
/**
 * Reads the plugin's table definitions and its database writes from the source,
 * so that a test can compare the columns a write names with the columns the
 * table has. It follows plain PHP only: literals, constants, local variables,
 * and helpers that return a table name. Whatever it cannot follow it counts.
 */

/** An array of the source: the keys that could be read, and whether those are all of them. */
final class Scanned_Row {
    /** @var array<string,array{0:list<PhpToken>,1:array<string,mixed>}> Unread values by key. */
    public array $cells = [];
    public bool $whole = true;

    public function add( ?Scanned_Row $other ): void {
        if ( null === $other ) { $this->whole = false; return; }
        $this->cells += $other->cells;
        $this->whole = $this->whole && $other->whole;
    }
}

final class Database_Write_Scanner {
    /** Stands for a part of a string that could not be read. */
    private const GAP = "\x01";
    private const RECEIVER = '/^(?:\$(?:wpdb|db|database)|(?:wpdb|db|database))$/';

    /** @var array<string,list<PhpToken>> */
    private array $files = [];
    /** @var array<string,array{file:string,class:string,name:string,open:int,close:int,params:array<int,array{0:string,1:list<PhpToken>}>}> */
    private array $functions = [];
    /** @var array<string,list<PhpToken>> Class constants, by "Class::NAME". */
    private array $constants = [];
    /** @var array<string,array{0:list<PhpToken>,1:array<string,mixed>}> Property assignments, by "Class->name". */
    private array $properties = [];
    /** @var list<array{0:string,1:int}> Where SQL statements that write begin: function and position. */
    private array $sql = [];

    /** @param list<string> $paths */
    public function __construct( array $paths ) {
        foreach ( $paths as $path ) {
            $skip = [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML ];
            $this->files[ $path ] = array_values( array_filter( PhpToken::tokenize( (string) file_get_contents( $path ) ), static fn( $token ) => ! $token->is( $skip ) ) );
            $this->index( $path );
        }
    }

    private function index( string $path ): void {
        $tokens = $this->files[ $path ];
        $class  = '';
        $end    = -1;
        $found  = [];
        foreach ( $tokens as $i => $token ) {
            if ( $i > $end ) $class = '';
            if ( $token->is( [ T_CLASS, T_TRAIT ] ) && ( $tokens[ $i + 1 ] ?? null )?->is( T_STRING ) ) {
                $class = $tokens[ $i + 1 ]->text;
                $end   = $this->closing( $tokens, $this->next( $tokens, $i, '{' ) );
            } elseif ( $token->is( T_CONST ) && '' !== $class ) {
                $equals = $this->next( $tokens, $i, '=' );
                $this->constants[ $class . '::' . $tokens[ $equals - 1 ]->text ] = array_slice( $tokens, $equals + 1, $this->next( $tokens, $equals, ';' ) - $equals - 1 );
            } elseif ( $token->is( T_FUNCTION ) ) {
                $name = $tokens[ $i + 1 ]->text === '&' ? $tokens[ $i + 2 ] : $tokens[ $i + 1 ];
                if ( ! $name->is( T_STRING ) ) continue;
                $paren = $this->next( $tokens, $i, '(' );
                $close = $this->closing( $tokens, $paren );
                $open  = $close;
                while ( ! in_array( $tokens[ $open ]->text, [ '{', ';' ], true ) ) ++$open;
                if ( ';' === $tokens[ $open ]->text ) continue;
                $params = [];
                foreach ( $this->split( array_slice( $tokens, $paren + 1, $close - $paren - 1 ), ',' ) as $param ) {
                    $parts    = $this->split( $param, '=' );
                    $params[] = [ end( $parts[0] )->text, $parts[1] ?? [] ];
                }
                $found[] = $class . '::' . $name->text;
                $this->functions[ $class . '::' . $name->text ] = [ 'file' => $path, 'class' => $class, 'name' => $name->text, 'open' => $open, 'close' => $this->closing( $tokens, $open ), 'params' => $params ];
            }
        }
        foreach ( $found as $key ) {
            $function = $this->functions[ $key ];
            for ( $i = $function['open']; $i < $function['close']; ++$i ) {
                if ( in_array( $tokens[ $i ]->id, [ ord( '"' ), T_CONSTANT_ENCAPSED_STRING, T_START_HEREDOC ], true ) && preg_match( '/^["\'\s]*(?:CREATE|ALTER|INSERT|REPLACE|UPDATE)\s/i', $tokens[ $i ]->text . $tokens[ $i + 1 ]->text ) ) $this->sql[] = [ $key, $i ];
                if ( '$this' !== $tokens[ $i ]->text || '->' !== $tokens[ $i + 1 ]->text || '=' !== $tokens[ $i + 3 ]->text ) continue;
                $this->properties[ $function['class'] . '->' . $tokens[ $i + 2 ]->text ] = [ array_slice( $tokens, $i + 4, $this->next( $tokens, $i, ';' ) - $i - 4 ), $this->scope( $function, $i ) ];
            }
        }
    }

    /** @return array<string,array<string,string>> Column definitions by table (without the prefix) and column. */
    public function tables(): array {
        $tables = [];
        foreach ( $this->statements( '/CREATE\s+TABLE/i' ) as $sql ) {
            if ( ! preg_match( '/^\s*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?\x01?(\w+)`?\s*\((.*)\)/is', $sql['text'], $match ) ) continue;
            $tables[ $match[1] ] = $this->columns( $match[2] );
        }
        // A command may add a column to a table that an installer has defined without it.
        foreach ( $this->statements( '/ALTER\s+TABLE/i' ) as $sql ) {
            if ( ! preg_match( '/^\s*ALTER\s+TABLE\s+`?(\w+)`?\s+ADD\s+COLUMN\s+(.*)$/is', $sql['text'], $match ) || ! isset( $tables[ $match[1] ] ) ) continue;
            $tables[ $match[1] ] += $this->columns( $match[2] );
        }
        return $tables;
    }

    /** @return array<string,string> */
    public function columns( string $body ): array {
        $columns = [];
        foreach ( preg_split( '/,(?![^(]*\))/', (string) preg_replace( '/^\s*--.*$/m', '', $body ) ) ?: [] as $line ) {
            if ( ! preg_match( '/^\s*`?(\w+)`?\s+(.+)$/s', $line, $match ) || preg_match( '/^(PRIMARY|UNIQUE|KEY|INDEX|FULLTEXT|CONSTRAINT)$/i', $match[1] ) ) continue;
            $columns[ $match[1] ] = trim( $match[2] );
        }
        return $columns;
    }

    /**
     * Every write of the plugin. "table" is null where it could not be read, and
     * "data" holds the named columns; "whole" says whether it names them all.
     *
     * @return list<array{kind:string,at:string,table:?string,data:list<string>,where:list<string>,whole:bool}>
     */
    public function writes(): array {
        $writes   = [];
        $wrappers = [];
        foreach ( $this->functions as $key => $function ) {
            $tokens = $this->files[ $function['file'] ];
            for ( $i = $function['open']; $i < $function['close']; ++$i ) {
                if ( '(' !== $tokens[ $i ]->text || '->' !== $tokens[ $i - 2 ]->text || ! in_array( $tokens[ $i - 1 ]->text, [ 'insert', 'update', 'replace' ], true ) || ! preg_match( self::RECEIVER, $tokens[ $i - 3 ]->text ) ) continue;
                $arguments = $this->split( array_slice( $tokens, $i + 1, $this->closing( $tokens, $i ) - $i - 1 ), ',' );
                $names     = array_column( $function['params'], 0 );
                $position  = 1 === count( $arguments[0] ) ? array_search( $arguments[0][0]->text, $names, true ) : false;
                $data      = 1 === count( $arguments[1] ) ? array_search( $arguments[1][0]->text, $names, true ) : false;
                if ( false !== $position && false !== $data ) {
                    // A helper that passes its table and its values on: its callers are the writers.
                    $wrappers[ $function['class'] . '::' . $function['name'] ] = [ $tokens[ $i - 1 ]->text, $position, $data, array_search( ( $arguments[2][0] ?? null )?->text, $names, true ) ];
                    continue;
                }
                $writes[] = $this->write( $tokens[ $i - 1 ]->text, $function, $i, $arguments[0], $arguments[1], $arguments[2] ?? [] );
            }
        }
        foreach ( $this->functions as $function ) {
            $tokens = $this->files[ $function['file'] ];
            for ( $i = $function['open']; $i < $function['close']; ++$i ) {
                if ( '(' !== $tokens[ $i ]->text || ! in_array( $tokens[ $i - 2 ]->text, [ '->', '::' ], true ) || ! in_array( $tokens[ $i - 3 ]->text, [ '$this', 'self' ], true ) ) continue;
                $wrapper = $wrappers[ $function['class'] . '::' . $tokens[ $i - 1 ]->text ] ?? null;
                if ( null === $wrapper ) continue;
                $arguments = $this->split( array_slice( $tokens, $i + 1, $this->closing( $tokens, $i ) - $i - 1 ), ',' );
                $writes[]  = $this->write( $wrapper[0], $function, $i, $arguments[ $wrapper[1] ], $arguments[ $wrapper[2] ], 'update' === $wrapper[0] && false !== $wrapper[3] ? ( $arguments[ $wrapper[3] ] ?? [] ) : [] );
            }
        }
        foreach ( $this->statements( '/^\s*(?:(?:INSERT|REPLACE)\s+(?:IGNORE\s+)?INTO\s|UPDATE\s+\S+\s.*\bSET\s)/is' ) as $sql ) {
            foreach ( $this->statement_columns( $sql['text'] ) as $table => $columns ) {
                $named    = array_values( array_filter( $columns, static fn( $column ) => ! str_contains( $column, self::GAP ) ) );
                $writes[] = [ 'kind' => preg_match( '/^\s*UPDATE/i', $sql['text'] ) ? 'update' : 'insert', 'at' => $sql['at'], 'table' => preg_match( '/^\w+$/', (string) $table ) ? (string) $table : null, 'data' => $named, 'where' => [], 'whole' => $named === $columns ];
            }
        }
        return $writes;
    }

    /**
     * The columns a statement writes, by table. An UPDATE may join tables and name them by an alias.
     *
     * @return array<string,list<string>>
     */
    private function statement_columns( string $sql ): array {
        if ( preg_match( '/^\s*(?:INSERT|REPLACE)\s+(?:IGNORE\s+)?INTO\s+`?([^\s`(]+)`?\s*\(([^()]*)\)/is', $sql, $match ) ) return [ $match[1] => array_map( static fn( $column ) => trim( $column, " \t\r\n`" ), explode( ',', $match[2] ) ) ];
        if ( ! preg_match( '/^\s*UPDATE\s+(.*?)\sSET\s+(.*?)(?:\sWHERE\s.*)?$/is', $sql, $match ) ) return [ self::GAP => [ self::GAP ] ];
        preg_match_all( '/(?:^|\sJOIN\s+|,\s*)`?([^\s`,]+)`?(?:\s+(?:AS\s+)?(?!(?:INNER|LEFT|RIGHT|JOIN|ON)\b)(\w+))?/i', $match[1], $names, PREG_SET_ORDER );
        $tables = [];
        foreach ( $names as $name ) $tables[ $name[2] ?? $name[1] ] = $name[1];
        // Brackets hold values, so a comparison inside them is no assignment.
        $assignments = (string) preg_replace( '/\((?:[^()]|(?R))*\)/', '', $match[2] );
        $columns     = str_contains( $assignments, self::GAP ) ? [ reset( $tables ) => [ self::GAP ] ] : [];
        preg_match_all( '/(?:^|,)\s*(?:`?(\w+)`?\.)?`?(\w+)`?\s*=/', $assignments, $names, PREG_SET_ORDER );
        foreach ( $names as $name ) $columns[ '' === $name[1] ? reset( $tables ) : $tables[ $name[1] ] ?? self::GAP ][] = $name[2];
        return $columns ?: [ self::GAP => [ self::GAP ] ];
    }

    /** @return array{kind:string,at:string,table:?string,data:list<string>,where:list<string>,whole:bool} */
    private function write( string $kind, array $function, int $position, array $table, array $data, array $where ): array {
        $scope = $this->scope( $function, $position );
        $name  = $this->value( $table, $scope );
        $row   = $this->value( $data, $scope );
        $match = 'update' === $kind ? $this->value( $where, $scope ) : null;
        return [
            'kind'  => 'update' === $kind ? 'update' : 'insert',
            'at'    => $function['file'] . ':' . $this->files[ $function['file'] ][ $position ]->line,
            'table' => is_string( $name ) && preg_match( '/^\w+$/', $name ) ? $name : null,
            'data'  => $row instanceof Scanned_Row ? array_map( 'strval', array_keys( $row->cells ) ) : [],
            'where' => $match instanceof Scanned_Row ? array_map( 'strval', array_keys( $match->cells ) ) : [],
            'whole' => $row instanceof Scanned_Row && $row->whole,
        ];
    }

    /** @return list<array{at:string,text:string}> Every string of the plugin that matches, with its variables read. */
    private function statements( string $pattern ): array {
        $found = [];
        foreach ( $this->sql as [ $key, $from ] ) {
            $function = $this->functions[ $key ];
            $tokens   = $this->files[ $function['file'] ];
            // Take the whole concatenation, so that a name joined from parts is read as one.
            $end = $from + $this->string_length( $tokens, $from );
            while ( '.' === $tokens[ $end ]->text ) {
                ++$end;
                while ( ! in_array( $tokens[ $end ]->text, [ '.', ',', ';', ')', ']', '?', ':' ], true ) ) $end = in_array( $tokens[ $end ]->text, [ '(', '[', '{' ], true ) ? $this->closing( $tokens, $end ) + 1 : $end + max( 1, $this->string_length( $tokens, $end ) );
            }
            $scope = $this->scope( $function, $from );
            $text  = $this->value( array_slice( $tokens, $from, $end - $from ), $scope );
            if ( is_string( $text ) && preg_match( $pattern, $text ) ) $found[] = [ 'at' => $function['file'] . ':' . $tokens[ $from ]->line, 'text' => $this->named( $text, $tokens, $end, $scope ) ];
        }
        return $found;
    }

    /** The statement with its %i placeholders filled from the arguments that follow it. */
    private function named( string $text, array $tokens, int $comma, array $scope ): string {
        if ( ! str_contains( $text, '%i' ) || ',' !== $tokens[ $comma ]->text ) return $text;
        $arguments = $this->split( array_slice( $tokens, $comma + 1, $this->next( $tokens, $comma, ')' ) - $comma - 1 ), ',' );
        if ( 1 === count( $arguments ) && in_array( $arguments[0][0]->text, [ '[', 'array' ], true ) ) $arguments = $this->split( array_slice( $arguments[0], '[' === $arguments[0][0]->text ? 1 : 2, -1 ), ',' );
        $index = 0;
        return (string) preg_replace_callback( '/%[idsfF]/', function ( $match ) use ( &$index, $arguments, $scope ) {
            $argument = $arguments[ $index++ ] ?? [];
            $name     = '%i' === $match[0] ? $this->value( $argument, $scope ) : $match[0];
            return is_string( $name ) ? $name : self::GAP;
        }, $text );
    }

    /** Number of tokens of the string that starts here, or 0. */
    private function string_length( array $tokens, int $i ): int {
        if ( $tokens[ $i ]->is( T_CONSTANT_ENCAPSED_STRING ) ) return 1;
        if ( '"' !== $tokens[ $i ]->text && ! $tokens[ $i ]->is( T_START_HEREDOC ) ) return 0;
        $end = $i + 1;
        while ( '"' !== $tokens[ $end ]->text && ! $tokens[ $end ]->is( T_END_HEREDOC ) ) ++$end;
        return $end - $i + 1;
    }

    /** @return array<string,mixed> */
    private function scope( array $function, int $position, array $arguments = [], int $depth = 0 ): array {
        return [ 'function' => $function, 'position' => $position, 'arguments' => $arguments, 'depth' => $depth ];
    }

    /** @param list<PhpToken> $tokens */
    private function value( array $tokens, array $scope ): string|Scanned_Row|null {
        if ( [] === $tokens || $scope['depth'] > 12 ) return null;
        ++$scope['depth'];
        while ( $tokens[0]->is( T_STRING_CAST ) || ( '(' === $tokens[0]->text && $this->closing( $tokens, 0 ) === count( $tokens ) - 1 ) ) $tokens = array_slice( $tokens, 1, '(' === $tokens[0]->text ? -1 : null );
        $choices = $this->split( $tokens, '?' );
        if ( 2 === count( $choices ) ) {
            $sides = array_map( fn( $side ) => $this->value( $side, $scope ), $this->split( $choices[1], ':' ) );
            if ( 2 !== count( $sides ) ) return null;
            if ( ! $sides[0] instanceof Scanned_Row || ! $sides[1] instanceof Scanned_Row ) return $this->only( $sides );
            // Both rows may be written; a key that only one of them names is still a column.
            $row = clone $sides[0];
            $row->whole = $row->whole && $sides[1]->whole && [] === array_diff_key( $sides[0]->cells, $sides[1]->cells );
            $row->cells += $sides[1]->cells;
            return $row;
        }
        $terms = $this->split( $tokens, '+' );
        if ( count( $terms ) > 1 ) {
            $row = new Scanned_Row();
            foreach ( $terms as $term ) { $part = $this->value( $term, $scope ); $row->add( $part instanceof Scanned_Row ? $part : null ); }
            return $row;
        }
        $parts = $this->split( $tokens, '.' );
        if ( count( $parts ) > 1 ) {
            $text = '';
            foreach ( $parts as $part ) { $piece = $this->value( $part, $scope ); $text .= is_string( $piece ) ? $piece : self::GAP; }
            return $text;
        }
        return $this->single( $this->split( $tokens, '??' )[0], $scope );
    }

    /** The one value among the choices of a name: a helper may also return an empty name when there is no database. */
    private function only( array $choices ): string|Scanned_Row|null {
        $named = array_values( array_unique( array_filter( $choices, static fn( $choice ) => '' !== $choice ), SORT_REGULAR ) );
        return [] === $named && [] !== $choices ? '' : ( 1 === count( $named ) ? $named[0] : null );
    }

    private function single( array $tokens, array $scope ): string|Scanned_Row|null {
        $first = $tokens[0];
        $last  = count( $tokens ) - 1;
        if ( 0 === $last && $first->is( T_CONSTANT_ENCAPSED_STRING ) ) return stripslashes( substr( $first->text, 1, -1 ) );
        if ( '"' === $first->text || $first->is( T_START_HEREDOC ) ) return $this->text( array_slice( $tokens, 1, -1 ), $scope );
        // WordPress's own tables are properties of wpdb: $wpdb->posts is the table "posts".
        if ( $last >= 2 && '->' === $tokens[ $last - 1 ]->text && $tokens[ $last ]->is( T_STRING ) && preg_match( self::RECEIVER, $tokens[ $last - 2 ]->text ) ) return in_array( $tokens[ $last ]->text, [ 'prefix', 'base_prefix' ], true ) ? '' : $tokens[ $last ]->text;
        if ( $first->is( T_ARRAY ) && '(' === ( $tokens[1] ?? null )?->text && $this->closing( $tokens, 1 ) === $last ) return $this->row( array_slice( $tokens, 2, -1 ), $scope );
        if ( '[' === $first->text && $this->closing( $tokens, 0 ) === $last ) return $this->row( array_slice( $tokens, 1, -1 ), $scope );
        if ( 0 === $last && $first->is( T_VARIABLE ) ) return $this->variable( $first->text, $scope );
        if ( ']' === $tokens[ $last ]->text ) {
            $open = $last;
            while ( $this->closing( $tokens, $open ) !== $last ) --$open;
            $row = $open > 0 ? $this->value( array_slice( $tokens, 0, $open ), $scope ) : null;
            $key = $this->value( array_slice( $tokens, $open + 1, -1 ), $scope );
            return $row instanceof Scanned_Row && is_string( $key ) && isset( $row->cells[ $key ] ) ? $this->value( $row->cells[ $key ][0], [ 'depth' => $scope['depth'] ] + $row->cells[ $key ][1] ) : null;
        }
        $class = in_array( $first->text, [ '$this', 'self', 'static' ], true ) ? $scope['function']['class'] : $first->text;
        if ( 2 === $last && '::' === $tokens[1]->text && isset( $this->constants[ $class . '::' . $tokens[2]->text ] ) ) return $this->value( $this->constants[ $class . '::' . $tokens[2]->text ], $this->scope( [ 'class' => $class ] + $scope['function'], 0, [], $scope['depth'] ) );
        if ( 2 === $last && '$this' === $first->text && isset( $this->properties[ $class . '->' . $tokens[2]->text ] ) ) {
            [ $value, $where ] = $this->properties[ $class . '->' . $tokens[2]->text ];
            return $this->value( $value, [ 'depth' => $scope['depth'] ] + $where );
        }
        if ( ')' !== $tokens[ $last ]->text ) return null;
        if ( 'new self' === implode( ' ', array_column( array_slice( $tokens, 1, 2 ), 'text' ) ) ) { $class = $scope['function']['class']; $tokens = array_slice( $tokens, $this->closing( $tokens, 0 ) ); $last = count( $tokens ) - 1; }
        $open = 1;
        while ( $open < $last && '(' !== $tokens[ $open ]->text ) ++$open;
        if ( $this->closing( $tokens, $open ) !== $last || ! in_array( $open, [ 1, 3 ], true ) ) return null;
        if ( 1 === $open && 'sanitize_key' === $first->text ) return $this->value( array_slice( $tokens, 2, -1 ), $scope );
        $arguments = array_map( static fn( $argument ) => [ $argument, $scope ], $this->split( array_slice( $tokens, $open + 1, -1 ), ',' ) );
        if ( 1 === $open && 'array_merge' === $first->text ) {
            $row = new Scanned_Row();
            foreach ( $arguments as $argument ) { $part = $this->value( $argument[0], $scope ); $row->add( $part instanceof Scanned_Row ? $part : null ); }
            return $row;
        }
        $function = $this->functions[ ( 3 === $open ? $class : '' ) . '::' . $tokens[ $open - 1 ]->text ] ?? null;
        return null === $function ? null : $this->returned( $function, $arguments, $scope['depth'] );
    }

    /** What a helper returns, when that is the same at each of its return statements. */
    private function returned( array $function, array $arguments, int $depth ): string|Scanned_Row|null {
        $tokens  = $this->files[ $function['file'] ];
        $returns = [];
        for ( $i = $function['open']; $i < $function['close']; ++$i ) {
            if ( $tokens[ $i ]->is( T_RETURN ) ) $returns[] = $this->value( array_slice( $tokens, $i + 1, $this->next( $tokens, $i, ';' ) - $i - 1 ), $this->scope( $function, $i, $arguments, $depth ) );
        }
        return $this->only( $returns );
    }

    private function text( array $tokens, array $scope ): string {
        $text = '';
        for ( $i = 0; $i < count( $tokens ); ++$i ) {
            if ( $tokens[ $i ]->is( T_ENCAPSED_AND_WHITESPACE ) ) { $text .= stripcslashes( $tokens[ $i ]->text ); continue; }
            $length = 1;
            if ( $tokens[ $i ]->is( T_CURLY_OPEN ) ) {
                $length = $this->closing( $tokens, $i ) - $i + 1;
                $value  = $this->value( array_slice( $tokens, $i + 1, $length - 2 ), $scope );
            } else {
                if ( '->' === ( $tokens[ $i + 1 ] ?? null )?->text ) $length = 3;
                $value = $this->value( array_slice( $tokens, $i, $length ), $scope );
            }
            $text .= is_string( $value ) ? $value : self::GAP;
            $i    += $length - 1;
        }
        return $text;
    }

    private function row( array $tokens, array $scope ): Scanned_Row {
        $row = new Scanned_Row();
        foreach ( $this->split( $tokens, ',' ) as $cell ) {
            $pair = $this->split( $cell, '=>' );
            if ( $cell[0]->is( T_ELLIPSIS ) ) { $part = $this->value( array_slice( $cell, 1 ), $scope ); $row->add( $part instanceof Scanned_Row ? $part : null ); continue; }
            $key = 2 === count( $pair ) ? $this->value( $pair[0], $scope ) : null;
            if ( is_string( $key ) && ! str_contains( $key, self::GAP ) ) $row->cells[ $key ] = [ $pair[1], $scope ];
            else $row->whole = false;
        }
        return $row;
    }

    /** The value a local variable has at the position: its last assignment, and the keys added since. */
    private function variable( string $name, array $scope ): string|Scanned_Row|null {
        $function = $scope['function'];
        $tokens   = $this->files[ $function['file'] ];
        $added    = new Scanned_Row();
        for ( $i = $scope['position'] - 1; $i > $function['open']; --$i ) {
            if ( $name !== $tokens[ $i ]->text || ! $tokens[ $i ]->is( T_VARIABLE ) ) continue;
            $follow = $tokens[ $i + 1 ]->text;
            $here   = [ 'position' => $i ] + $scope;
            if ( '[' === $follow ) {
                $close = $this->closing( $tokens, $i + 1 );
                $key   = $this->value( array_slice( $tokens, $i + 2, $close - $i - 2 ), $here );
                $after = $close + 1;
                while ( '[' === $tokens[ $after ]->text ) $after = $this->closing( $tokens, $after ) + 1;
                if ( '=' !== $tokens[ $after ]->text ) continue;
                if ( is_string( $key ) && ! str_contains( $key, self::GAP ) ) $added->cells += [ $key => [ array_slice( $tokens, $after + 1, $this->next( $tokens, $after, ';' ) - $after - 1 ), $here ] ];
                else $added->whole = false;
            } elseif ( '+=' === $follow || '=' === $follow ) {
                $value = $this->value( array_slice( $tokens, $i + 2, $this->next( $tokens, $i, ';' ) - $i - 2 ), $here );
                if ( '=' === $follow && ! $value instanceof Scanned_Row ) return [] === $added->cells ? $value : $this->open( $added );
                $added->add( $value instanceof Scanned_Row ? $value : null );
                if ( '=' === $follow ) return $added;
            } elseif ( $tokens[ $i - 1 ]->is( [ T_AS, T_DOUBLE_ARROW ] ) ) {
                return [] === $added->cells ? null : $this->open( $added );
            }
        }
        foreach ( $function['params'] ?? [] as $index => $param ) {
            if ( $param[0] !== $name ) continue;
            if ( isset( $scope['arguments'][ $index ] ) ) return $this->value( $scope['arguments'][ $index ][0], [ 'depth' => $scope['depth'] ] + $scope['arguments'][ $index ][1] );
            if ( [] !== $param[1] && [] !== $scope['arguments'] ) return $this->value( $param[1], $scope );
        }
        return [] === $added->cells ? null : $this->open( $added );
    }

    private function open( Scanned_Row $row ): Scanned_Row {
        $row->whole = false;
        return $row;
    }

    /** @return list<list<PhpToken>> */
    private function split( array $tokens, string $separator ): array {
        $parts = [ [] ];
        $depth = 0;
        $quote = false;
        foreach ( $tokens as $token ) {
            if ( '"' === $token->text || $token->is( [ T_START_HEREDOC, T_END_HEREDOC ] ) ) $quote = ! $quote;
            if ( ! $quote && 0 === $depth && $separator === $token->text && ! $token->is( T_ENCAPSED_AND_WHITESPACE ) ) { $parts[] = []; continue; }
            if ( in_array( $token->text, [ '(', '[', '{', '${' ], true ) ) ++$depth;
            elseif ( in_array( $token->text, [ ')', ']', '}' ], true ) ) --$depth;
            $parts[ count( $parts ) - 1 ][] = $token;
        }
        if ( [] === end( $parts ) ) array_pop( $parts );
        return $parts;
    }

    /** Position of the bracket that closes the one at the position. */
    private function closing( array $tokens, int $open ): int {
        $depth = 0;
        for ( $i = $open; $i < count( $tokens ); ++$i ) {
            if ( $tokens[ $i ]->is( T_ENCAPSED_AND_WHITESPACE ) ) continue;
            if ( in_array( $tokens[ $i ]->text, [ '(', '[', '{', '${' ], true ) ) ++$depth;
            elseif ( in_array( $tokens[ $i ]->text, [ ')', ']', '}' ], true ) && 0 === --$depth ) return $i;
        }
        return count( $tokens );
    }

    /** Position of the next such token outside brackets. */
    private function next( array $tokens, int $from, string $text ): int {
        for ( $i = $from + 1; $i < count( $tokens ); ++$i ) {
            if ( $text === $tokens[ $i ]->text && ! $tokens[ $i ]->is( T_ENCAPSED_AND_WHITESPACE ) ) return $i;
            if ( in_array( $tokens[ $i ]->text, [ '(', '[', '{', '${' ], true ) && ! $tokens[ $i ]->is( T_ENCAPSED_AND_WHITESPACE ) ) $i = $this->closing( $tokens, $i );
        }
        return count( $tokens );
    }
}
