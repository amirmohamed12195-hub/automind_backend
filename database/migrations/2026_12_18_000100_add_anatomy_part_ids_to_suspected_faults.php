<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suspected_faults', function (Blueprint $table): void {
            $table->json('anatomy_part_ids')->nullable()->after('severity');
        });
    }

    public function down(): void
    {
        Schema::table('suspected_faults', function (Blueprint $table): void {
            $table->dropColumn('anatomy_part_ids');
        });
    }
};
