<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up()
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS vector');
        DB::statement('ALTER TABLE kbli_data ALTER COLUMN vectorize TYPE vector(768) USING vectorize::vector(768)');
    }

    public function down()
    {
        DB::statement('ALTER TABLE kbli_data ALTER COLUMN vectorize TYPE text');
    }
};
