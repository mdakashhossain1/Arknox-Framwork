<?php

declare(strict_types=1);

namespace Arknox\Native\Server;

use Arknox\Database\Eloquent\Model;
use Arknox\Database\Eloquent\SoftDeletes;
use Arknox\Database\Eloquent\SoftDeletingScope;
use Arknox\Support\Facades\Schema;
use ReflectionClass;

/**
 * Decides at build time whether an Eloquent model behaves the way the native runtime
 * reproduces it, and describes its columns. Anything with hooks into Eloquent's lifecycle
 * (events, observers, scopes, accessors, mutators) stays on PHP.
 */
final class ModelCompiler
{
    private const CASTS = [
        'datetime' => 'DateTime', 'immutable_datetime' => 'DateTime',
        'bool' => 'Bool', 'boolean' => 'Bool',
        'int' => 'Int', 'integer' => 'Int',
        'float' => 'Float', 'double' => 'Float', 'real' => 'Float',
    ];

    /** @var array<string, array{hidden: list<string>, casts: string}> */
    private array $described = [];

    public static function isModel(string $class): bool
    {
        return class_exists($class) && is_subclass_of($class, Model::class) && ! (new ReflectionClass($class))->isAbstract();
    }

    /**
     * @param class-string<Model> $class
     * @return array{hidden: list<string>, casts: string}
     */
    public function describe(string $class): array
    {
        if (isset($this->described[$class])) {
            return $this->described[$class];
        }

        $model = new $class();
        $connection = $model->getConnection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getName() !== config('database.default')) {
            throw new Unsupported('Eloquent models are compiled on the default SQLite connection');
        }
        foreach ($model->getGlobalScopes() as $scope) {
            if (! $scope instanceof SoftDeletingScope) {
                throw new Unsupported("{$class} has global scopes");
            }
        }
        $this->noListeners($class, ['retrieved']);
        $defaults = (new ReflectionClass($class))->getDefaultProperties();
        if (($defaults['with'] ?? []) !== [] || ($defaults['withCount'] ?? []) !== []) {
            throw new Unsupported("{$class} eager-loads relations");
        }
        if ($model->getAppends() !== [] || $model->getVisible() !== []) {
            throw new Unsupported("{$class} uses \$appends or \$visible");
        }
        if (config('app.timezone') !== 'UTC' || $model->getDateFormat() !== 'Y-m-d H:i:s') {
            throw new Unsupported('Eloquent dates are compiled for UTC and Y-m-d H:i:s');
        }

        $casts = $model->getCasts();
        foreach ($model->getDates() as $date) {
            $casts[$date] ??= 'datetime';
        }
        $entries = [];
        foreach (Schema::connection($model->getConnectionName())->getColumnListing($model->getTable()) as $column) {
            if ($model->hasGetMutator($column) || $model->hasAttributeGetMutator($column)) {
                throw new Unsupported("{$class} has an accessor for {$column}");
            }
            if (! isset($casts[$column]) || $casts[$column] === 'hashed') {
                continue;
            }
            $cast = self::CASTS[strtolower((string) $casts[$column])] ?? throw new Unsupported("the {$casts[$column]} cast on {$class}::{$column} is not compiled yet");
            $entries[] = '(' . Rust::string($column) . ", Cast::{$cast})";
        }

        return $this->described[$class] = ['hidden' => array_values($model->getHidden()), 'casts' => '&[' . implode(', ', $entries) . ']'];
    }

    /**
     * @param class-string<Model> $class
     * @param list<string> $events
     */
    public function writable(string $class, array $events): Model
    {
        $this->describe($class);
        $this->noListeners($class, [...$events, 'saving', 'saved']);
        $model = new $class();
        if ($model->getTouchedRelations() !== [] || $model->usesUniqueIds() || in_array(SoftDeletes::class, class_uses_recursive($class), true)) {
            throw new Unsupported("{$class} touches relations, uses unique ids or soft deletes");
        }

        return $model;
    }

    /**
     * The attributes fill() keeps, in order; a key that would throw or be transformed stops compilation.
     *
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    public function fillable(Model $model, array $attributes): array
    {
        $kept = [];
        foreach ($attributes as $key => $value) {
            $key = (string) $key;
            if (! $model->isFillable($key)) {
                if ($model->totallyGuarded() || Model::preventsSilentlyDiscardingAttributes()) {
                    throw new Unsupported("{$key} is not fillable on " . $model::class);
                }

                continue;
            }
            if ($model->hasSetMutator($key) || $model->hasAttributeSetMutator($key) || $model->hasCast($key) || in_array($key, $model->getDates(), true) || str_contains($key, '->')) {
                throw new Unsupported("{$key} has a mutator or cast on " . $model::class);
            }
            $kept[$key] = $value;
        }

        return $kept;
    }

    /**
     * @param list<string> $events
     */
    private function noListeners(string $class, array $events): void
    {
        $dispatcher = Model::getEventDispatcher();
        foreach ($events as $event) {
            if ($dispatcher !== null && $dispatcher->hasListeners("eloquent.{$event}: {$class}")) {
                throw new Unsupported("{$class} has {$event} listeners or observers");
            }
        }
    }
}
