<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('master_kategoris', 'sla_jam')) {
            Schema::table('master_kategoris', function (Blueprint $table) {
                $table->unsignedInteger('sla_jam')->default(24)->after('nama_kategori');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('master_kategoris', 'sla_jam')) {
            Schema::table('master_kategoris', function (Blueprint $table) {
                $table->dropColumn('sla_jam');
            });
        }
    }
};

