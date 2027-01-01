<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'diagnostics';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);
        $schema->create('withdrawals', function (Blueprint $t) {
            $t->uuid('tester')->primary();
        });
        $schema->create('evidence', function (Blueprint $t) {
            $t->uuid('tester');
            $t->uuid('trip');
            $t->uuid('batch');
            $t->integer('seq');
            $t->bigInteger('at');
            $t->bigInteger('received')->index();
            $t->string('frontend');
            $t->string('backend');
            $t->integer('dropped');
            $t->text('payload');
            $t->primary(['tester', 'trip', 'seq']);
            $t->index(['tester', 'at']);
            $t->index(['tester', 'batch']);
            $t->index(['trip', 'seq']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('evidence');
        Schema::connection($this->connection)->dropIfExists('withdrawals');
    }
};
