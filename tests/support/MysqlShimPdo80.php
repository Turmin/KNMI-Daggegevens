<?php
final class MysqlShimPdo extends PDO {
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        return $fetchMode === null
            ? parent::query(mysqlShimRewrite($query))
            : parent::query(mysqlShimRewrite($query), $fetchMode, ...$fetchModeArgs);
    }
}
