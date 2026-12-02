<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('streams', function (Blueprint $table) {
            $table->id();
            $table->string('platform_key', 40);
            $table->string('room_key', 80);
            $table->string('room_label', 120);
            $table->string('source', 10);
            $table->timestampTz('last_received_at', 3)->nullable();
            $table->timestampTz('last_provider_at', 3)->nullable();
            $table->unsignedBigInteger('demo_next_index')->default(0);
            $table->unsignedInteger('coverage_gap_seconds')->nullable();
            $table->timestampsTz();
            $table->unique(['platform_key', 'room_key', 'source']);
        });

        Schema::create('rounds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stream_id')->constrained()->cascadeOnDelete();
            $table->string('external_round_id', 120);
            $table->unsignedBigInteger('provider_sequence')->nullable();
            $table->string('state', 12);
            $table->timestampTz('provider_started_at', 3)->nullable();
            $table->timestampTz('provider_ended_at', 3)->nullable();
            $table->timestampTz('received_started_at', 3)->nullable();
            $table->timestampTz('received_ended_at', 3)->nullable();
            $table->decimal('current_multiplier', 12, 2)->nullable();
            $table->timestampTz('last_tick_provider_at', 3)->nullable();
            $table->decimal('final_multiplier', 12, 2)->nullable();
            $table->string('colour', 8)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestampTz('rules_evaluated_at', 3)->nullable();
            $table->timestampsTz();
            $table->unique(['stream_id', 'external_round_id']);
            $table->index(['stream_id', 'provider_ended_at']);
            $table->index(['stream_id', 'colour']);
        });

        Schema::create('feed_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stream_id')->constrained()->cascadeOnDelete();
            $table->string('event_key', 64);
            $table->string('type', 20);
            $table->string('external_round_id', 120)->nullable();
            $table->timestampTz('provider_at', 3)->nullable();
            $table->timestampTz('received_at', 3);
            $table->jsonb('payload');
            $table->timestampTz('processed_at', 3)->nullable();
            $table->string('rejected_reason', 120)->nullable();
            $table->timestampTz('created_at', 3)->nullable();
            $table->unique(['stream_id', 'event_key']);
        });

        Schema::create('coverage_intervals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stream_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('starts_at', 3);
            $table->timestampTz('ends_at', 3);
            $table->index(['stream_id', 'starts_at']);
        });

        Schema::create('rule_versions', function (Blueprint $table) {
            $table->id();
            $table->string('rule_code', 40);
            $table->unsignedInteger('version');
            $table->jsonb('params');
            $table->boolean('enabled')->default(true);
            $table->timestampTz('effective_from', 3);
            $table->timestampTz('effective_until', 3)->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestampsTz();
            $table->unique(['rule_code', 'version']);
        });

        Schema::create('forecasts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stream_id')->constrained()->cascadeOnDelete();
            $table->foreignId('rule_version_id')->constrained();
            $table->string('rule_code', 40);
            $table->string('mode', 10);
            $table->string('forecast_key', 120);
            $table->string('variant', 60)->nullable();
            $table->string('target_kind', 20);
            $table->string('target_description', 200);
            $table->jsonb('target');
            $table->timestampTz('issued_at', 3);
            $table->timestampTz('window_starts_at', 3)->nullable();
            $table->timestampTz('window_ends_at', 3)->nullable();
            $table->foreignId('anchor_round_id')->nullable()->constrained('rounds');
            $table->unsignedInteger('horizon_rounds')->nullable();
            $table->string('state', 10)->default('pending');
            $table->string('unscored_reason', 120)->nullable();
            $table->foreignId('matched_round_id')->nullable()->constrained('rounds');
            $table->timestampTz('scored_at', 3)->nullable();
            $table->unsignedInteger('revision_count')->default(0);
            $table->jsonb('features')->nullable();
            $table->timestampsTz();
            $table->unique(['stream_id', 'rule_version_id', 'forecast_key']);
            $table->index(['stream_id', 'state']);
        });

        Schema::create('forecast_triggers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('forecast_id')->constrained()->cascadeOnDelete();
            $table->foreignId('round_id')->constrained();
            $table->timestampTz('triggered_at', 3);
            $table->decimal('multiplier', 12, 2);
            $table->timestampTz('created_at', 3)->nullable();
            $table->unique(['forecast_id', 'round_id']);
        });

        Schema::create('next_round_estimates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stream_id')->constrained()->cascadeOnDelete();
            $table->string('mode', 10);
            $table->foreignId('after_round_id')->constrained('rounds');
            $table->foreignId('target_round_id')->nullable()->constrained('rounds');
            $table->timestampTz('issued_at', 3);
            $table->unsignedInteger('lookback_rounds');
            $table->unsignedInteger('historical_n');
            $table->unsignedInteger('historical_median_ms')->nullable();
            $table->unsignedInteger('historical_p25_ms')->nullable();
            $table->unsignedInteger('historical_p75_ms')->nullable();
            $table->string('feature_key', 60)->nullable();
            $table->unsignedInteger('feature_n')->default(0);
            $table->unsignedInteger('feature_median_ms')->nullable();
            $table->unsignedInteger('feature_p25_ms')->nullable();
            $table->unsignedInteger('feature_p75_ms')->nullable();
            $table->jsonb('range_baseline')->nullable();
            $table->unsignedInteger('range_baseline_n')->default(0);
            $table->jsonb('range_feature')->nullable();
            $table->unsignedInteger('range_feature_n')->default(0);
            $table->jsonb('range_feature_context')->nullable();
            $table->string('actual_category', 8)->nullable();
            $table->string('state', 10)->default('pending');
            $table->string('unscored_reason', 120)->nullable();
            $table->unsignedInteger('actual_ms')->nullable();
            $table->timestampsTz();
            $table->unique(['stream_id', 'after_round_id']);
        });

        Schema::create('lab_settings', function (Blueprint $table) {
            $table->string('key', 60)->primary();
            $table->jsonb('value');
            $table->timestampsTz();
        });

        Schema::create('platform_connections', function (Blueprint $table) {
            $table->id();
            $table->string('platform_key', 40)->unique();
            $table->string('status', 30);
            $table->string('oauth_state', 80)->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestampTz('token_expires_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('event_time_forecasts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stream_id')->constrained()->cascadeOnDelete();
            $table->string('mode', 10);
            $table->string('experiment_code', 30);
            $table->decimal('threshold_multiplier', 12, 2);
            $table->foreignId('first_round_id')->constrained('rounds');
            $table->foreignId('second_round_id')->constrained('rounds');
            $table->timestampTz('first_at', 3);
            $table->timestampTz('second_at', 3);
            $table->timestampTz('issued_at', 3);
            $table->timestampTz('predicted_at', 3);
            $table->timestampTz('baseline_predicted_at', 3)->nullable();
            $table->unsignedInteger('baseline_interval_n')->default(0);
            $table->foreignId('actual_round_id')->nullable()->constrained('rounds');
            $table->timestampTz('actual_at', 3)->nullable();
            $table->unsignedBigInteger('error_ms')->nullable();
            $table->unsignedBigInteger('baseline_error_ms')->nullable();
            $table->string('state', 10)->default('pending');
            $table->string('unscored_reason', 120)->nullable();
            $table->timestampsTz();
            $table->unique(['stream_id', 'experiment_code', 'second_round_id']);
        });
    }

    public function down(): void
    {
        foreach (['event_time_forecasts', 'platform_connections', 'lab_settings', 'next_round_estimates', 'forecast_triggers', 'forecasts', 'rule_versions', 'coverage_intervals', 'feed_events', 'rounds', 'streams'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
