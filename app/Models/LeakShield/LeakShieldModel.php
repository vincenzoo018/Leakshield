<?php

namespace App\Models\LeakShield;

use App\Support\LeakShield\LeakShieldDb;
use Illuminate\Database\Eloquent\Model;

/** Every LeakShield model lives on LeakShield's metadata database (its SQLite file when enabled). */
abstract class LeakShieldModel extends Model
{
    public function getConnectionName()
    {
        return LeakShieldDb::connection();
    }

    /**
     * Related TrackNGo models (User: reviewer, creator, approver, ...) stay on TrackNGo's database. Eloquent would
     * otherwise give them this model's connection, i.e. look for users inside LeakShield's SQLite file.
     */
    protected function newRelatedInstance($class)
    {
        return tap(new $class, function ($instance) {
            if (!$instance instanceof self && !$instance->getConnectionName()) {
                $instance->setConnection(config('database.default'));
            }
        });
    }
}
