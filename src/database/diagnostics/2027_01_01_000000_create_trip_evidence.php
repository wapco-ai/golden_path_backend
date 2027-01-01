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
        $schema->create('consents', function (Blueprint $t) {
            $t->uuid('tester');
            $t->string('binding');
            $t->string('digest');
            $t->bigInteger('expires')->index();
            $t->primary(['tester', 'binding']);
        });
        $schema->create('audit', function (Blueprint $t) {
            $t->bigInteger('operator')->nullable();
            $t->uuid('reference');
            $t->string('action');
            $t->string('result');
            $t->bigInteger('at')->index();
        });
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
            $t->string('capture_backend');
            $t->integer('bytes');
            $t->integer('dropped');
            $t->text('payload');
            $t->primary(['tester', 'trip', 'seq']);
            $t->index(['tester', 'received']);
            $t->index(['tester', 'at']);
            $t->index(['tester', 'batch']);
            $t->index(['trip', 'seq']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('consents');
        Schema::connection($this->connection)->dropIfExists('audit');
        Schema::connection($this->connection)->dropIfExists('evidence');
        Schema::connection($this->connection)->dropIfExists('withdrawals');
    }
};
