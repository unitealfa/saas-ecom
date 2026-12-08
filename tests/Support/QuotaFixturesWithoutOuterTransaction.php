<?php

namespace Tests\Support;

trait QuotaFixturesWithoutOuterTransaction
{
    protected array $connectionsToTransact = [];
}
