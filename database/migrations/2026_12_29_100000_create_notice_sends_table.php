<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Кому вже надіслано службове повідомлення (notices:send): щоб розсилка партіями не дублювала листи.
 */
class CreateNoticeSendsTable extends Migration
{
    public function up()
    {
        Schema::create('notice_sends', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('notice', 50);
            $table->string('email', 191);
            $table->string('status', 20)->default('sent');   // sent / failed
            $table->timestamp('sent_at')->nullable();
            $table->unique(['notice', 'email']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('notice_sends');
    }
}
