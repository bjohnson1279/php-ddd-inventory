<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use ReflectionProperty;

trait UsesInMemorySqlite
{
    private ?Capsule $previousCapsuleInstance = null;
    private ?ConnectionResolverInterface $previousConnectionResolver = null;

    protected function bootInMemorySqlite(): Capsule
    {
        $ref = new ReflectionProperty(Capsule::class, 'instance');
        $ref->setAccessible(true);
        $this->previousCapsuleInstance = $ref->getValue();
        $this->previousConnectionResolver = Model::getConnectionResolver();

        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        return $capsule;
    }

    protected function restoreCapsuleState(): void
    {
        $ref = new ReflectionProperty(Capsule::class, 'instance');
        $ref->setAccessible(true);
        $ref->setValue(null, $this->previousCapsuleInstance);

        if ($this->previousConnectionResolver !== null) {
            Model::setConnectionResolver($this->previousConnectionResolver);
        } else {
            Model::unsetConnectionResolver();
        }
    }
}
