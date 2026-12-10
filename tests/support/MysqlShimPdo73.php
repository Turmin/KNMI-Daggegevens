<?php
final class MysqlShimPdo extends PDO {
    public function query($statement, ...$args) {
        return parent::query(mysqlShimRewrite($statement), ...$args);
    }
}
