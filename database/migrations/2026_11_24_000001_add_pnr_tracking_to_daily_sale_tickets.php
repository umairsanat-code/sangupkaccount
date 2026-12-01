<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PNR Tracker: the Daily Cash Book table (daily_sale_tickets) now also tracks each PNR's
 * ticketing time limit (TTL) and status.
 */
class AddPnrTrackingToDailySaleTickets extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('daily_sale_tickets')) {
            return;
        }

        // Accents (José, Peña…) and Urdu names could not be stored in latin1.
        DB::statement('ALTER TABLE daily_sale_tickets CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

        // Status: the code uses "reissue" but the enum only had "reissued", so choosing Reissue blanked the
        // status. Allow both, move the data over, then drop "reissued". A blank status can only come from that bug.
        DB::statement("ALTER TABLE daily_sale_tickets MODIFY status ENUM('issue','cancel','booked','reissued','reissue','expired','void','refunded') NULL DEFAULT 'issue'");
        // (updated_at = updated_at keeps MySQL's ON UPDATE CURRENT_TIMESTAMP from touching the dates)
        DB::table('daily_sale_tickets')->whereIn('status', ['reissued', ''])->update(['status' => 'reissue', 'updated_at' => DB::raw('updated_at')]);
        DB::statement("ALTER TABLE daily_sale_tickets MODIFY status ENUM('booked','issue','reissue','cancel','expired','void','refunded') NULL DEFAULT 'issue'");

        // Ticket numbers look like "157-2412345678" and a booking can have several.
        DB::statement('ALTER TABLE daily_sale_tickets MODIFY ticket_number VARCHAR(255) NULL');

        Schema::table('daily_sale_tickets', function (Blueprint $table) {
            $table->unsignedBigInteger('airline_id')->nullable()->after('system');
            $table->unsignedBigInteger('agent_id')->nullable()->after('airline_id');       // vendor / consolidator
            $table->string('route', 100)->nullable()->after('agent_id');
            $table->date('travel_date')->nullable()->after('route');
            $table->unsignedSmallInteger('pax_count')->nullable()->after('pax_name');
            $table->string('customer_phone', 60)->nullable()->after('pax_count');
            $table->dateTime('ticketed_at')->nullable()->after('ticket_number');           // UTC
            $table->index(['status', 'time_limit'], 'dst_status_time_limit_index');
        });

        // Same booking system typed in different ways → one spelling.
        $systems = [
            'Amadeus'              => ['AMADUES', 'AMADUED', 'AMADEUS', 'AMADEUSE'],
            'Sabre'                => ['SABRE', 'SBR'],
            'Galileo / Travelport' => ['GALELIO', 'GALILEO', 'TRAVELPORT'],
            'NDC EK'               => ['NDC EK', 'EMIRATES NDC', 'NDC EMIRATES'],
        ];
        foreach ($systems as $clean => $variants) {
            DB::table('daily_sale_tickets')->whereIn(DB::raw('UPPER(TRIM(`system`))'), $variants)
                ->update(['system' => $clean, 'updated_at' => DB::raw('updated_at')]);
        }
    }

    public function down()
    {
        if (!Schema::hasTable('daily_sale_tickets')) {
            return;
        }

        Schema::table('daily_sale_tickets', function (Blueprint $table) {
            $table->dropIndex('dst_status_time_limit_index');
            $table->dropColumn(['airline_id', 'agent_id', 'route', 'travel_date', 'pax_count', 'customer_phone', 'ticketed_at']);
        });

        DB::table('daily_sale_tickets')->whereIn('status', ['expired', 'void', 'refunded'])->update(['status' => 'cancel']);
        DB::statement("ALTER TABLE daily_sale_tickets MODIFY status ENUM('issue','cancel','booked','reissued','reissue') NULL DEFAULT 'issue'");
        DB::table('daily_sale_tickets')->where('status', 'reissue')->update(['status' => 'reissued']);
        DB::statement("ALTER TABLE daily_sale_tickets MODIFY status ENUM('issue','cancel','booked','reissued') NULL DEFAULT 'issue'");
        // ticket_number stays VARCHAR: converting text ticket numbers back to BIGINT would destroy them.
    }
}
