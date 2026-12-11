<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cheapest Flight Finder: every search with its parameters, progress and results (App\Models\FlightSearch).
 */
class CreateFlightSearchesTable extends Migration
{
    public function up()
    {
        if (Schema::hasTable('flight_searches')) {
            return;
        }

        Schema::create('flight_searches', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('trip_type', 20);
            $table->string('summary', 255);
            $table->json('params');
            $table->char('params_hash', 40)->index();
            $table->string('status', 20)->default('queued')->index();   // queued | running | done | failed
            $table->unsignedInteger('progress_done')->default(0);
            $table->unsignedInteger('progress_total')->default(0);
            $table->string('progress_note', 255)->nullable();
            $table->string('source', 30)->nullable();                   // serpapi | estimate
            $table->decimal('cheapest_price', 12, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->json('results')->nullable();
            $table->text('error')->nullable();
            $table->boolean('from_cache')->default(false);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down()
    {
        Schema::dropIfExists('flight_searches');
    }
}
