<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Harness-only schema for the polis-laravel statistic engine, mirroring the
 * shape a real consumer gets from polis-laravel's core + package migrations
 * (statistics owner + multi-dimensional columns + joins, target_statistics cell
 * store + dimension_key uniqueness, the normalized axis child table, and the
 * derived-dependencies table). The voting plugin's Phase-4 Statistic specs are
 * seeded into + recomputed against these tables.
 *
 * NOT part of the plugin's own migrations — a consumer app brings these via
 * polis-laravel. Kept consolidated here so the in-memory sqlite test DB has the
 * full multi-dimensional shape in one deterministic step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('statistics', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            // Multi-dimensional engine columns (polis-laravel package migrations).
            $table->string('kind')->default('count');
            $table->string('model');
            $table->json('dimensions')->nullable();
            $table->json('joins')->nullable();
            $table->json('measure')->nullable();
            $table->json('derived_definition')->nullable();
            $table->string('relation');
            $table->boolean('public')->default(false);
            // Polymorphic owner (nullable = global/public statistic).
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->string('owner_type')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['owner_type', 'owner_id'], 'statistics_owner_index');
        });

        Schema::create('statistic_filters', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('statistic_id');
            $table->string('field');
            $table->string('operator');
            $table->string('value')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('target_statistics', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('statistic_id');
            // Nullable morph: a cell may have NO primary target (keyed only by
            // the extra axes).
            $table->nullableMorphs('target');
            // Canonical hash of the extra axes ('' == a single-target cell).
            $table->string('dimension_key')->default('');
            $table->json('result')->nullable();
            $table->float('value')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(
                ['statistic_id', 'target_type', 'target_id', 'dimension_key'],
                'target_statistics_cell_unique',
            );
        });

        Schema::create('target_statistic_dimensions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('target_statistic_id');
            $table->unsignedBigInteger('statistic_id');
            $table->string('axis');
            $table->string('value_type')->nullable();
            $table->unsignedBigInteger('value_id')->nullable();
            $table->string('value_scalar')->nullable();
            $table->timestamps();

            $table->foreign('target_statistic_id')
                ->references('id')
                ->on('target_statistics')
                ->cascadeOnDelete();

            $table->index(['statistic_id', 'axis', 'value_id'], 'tsd_stat_axis_value_id');
            $table->index(['statistic_id', 'axis', 'value_scalar'], 'tsd_stat_axis_value_scalar');
            $table->index('target_statistic_id', 'tsd_parent');
        });

        Schema::create('statistic_dependencies', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('statistic_id');
            $table->unsignedBigInteger('depends_on_statistic_id');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->unique(
                ['statistic_id', 'depends_on_statistic_id'],
                'statistic_dependencies_unique',
            );
            $table->index('depends_on_statistic_id', 'statistic_dependencies_depends_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('statistic_dependencies');
        Schema::dropIfExists('target_statistic_dimensions');
        Schema::dropIfExists('target_statistics');
        Schema::dropIfExists('statistic_filters');
        Schema::dropIfExists('statistics');
    }
};
