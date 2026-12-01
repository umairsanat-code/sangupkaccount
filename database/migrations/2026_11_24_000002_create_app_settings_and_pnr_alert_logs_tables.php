<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateAppSettingsAndPnrAlertLogsTables extends Migration
{
    public function up()
    {
        // Small key/value store for settings that admins change in the app (no deploy needed).
        if (!Schema::hasTable('app_settings')) {
            Schema::create('app_settings', function (Blueprint $table) {
                $table->id();
                $table->string('key', 100)->unique();
                $table->text('value')->nullable();
                $table->timestamps();
            });
        }

        // One row per PNR + alert level + TTL + channel, so an alert is never sent twice and
        // alerts start again automatically when the time limit is changed.
        if (!Schema::hasTable('pnr_alert_logs')) {
            Schema::create('pnr_alert_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('daily_sale_ticket_id');
                $table->string('level', 20);          // due, urgent, last_call, passed
                $table->dateTime('ttl_at');           // the time limit (UTC) the alert was about
                $table->string('channel', 20);        // email, whatsapp
                $table->string('status', 10);         // sent, failed
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->text('error')->nullable();
                $table->dateTime('sent_at')->nullable();
                $table->timestamps();
                $table->unique(['daily_sale_ticket_id', 'level', 'ttl_at', 'channel'], 'pnr_alert_logs_unique');
                $table->index('daily_sale_ticket_id');
            });
        }

        $now = now();
        $defaults = [
            'pnr.hours_upcoming'  => '48',
            'pnr.hours_due'       => '24',
            'pnr.hours_urgent'    => '6',
            'pnr.hours_last_call' => '1',
            'pnr.alert_channels'  => 'both',
            // The addresses the old 1-hour / 20-minute reminder emailed (were hard-coded in app/Console/Kernel.php).
            'pnr.alert_emails'    => "sanat.saad@gmail.com\nsangutravel@gmail.com\nAI92470@GMAIL.COM\nSanguTravel@yahoo.com",
            'pnr.booking_systems' => "NDC TK\nAmadeus\nSabre\nGalileo / Travelport\nAirline website\nConsolidator\nNDC EK\nNDC LLEGO",
        ];
        foreach ($defaults as $key => $value) {
            if (!DB::table('app_settings')->where('key', $key)->exists()) {
                DB::table('app_settings')->insert(['key' => $key, 'value' => $value, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down()
    {
        Schema::dropIfExists('pnr_alert_logs');
        Schema::dropIfExists('app_settings');
    }
}
