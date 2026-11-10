<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (TableName::existsAndIsOwned('frontend_authoring_field_revisions', basename(__FILE__, '.php'))) {
            return;
        }

        Schema::create(TableName::resolve('frontend_authoring_field_revisions'), function (Blueprint $table): void {
            $table->id();
            $table->string('record_type');
            $table->unsignedBigInteger('record_id');
            $table->string('field');
            $table->unsignedBigInteger('revision')->default(1);

            $table->unique(
                ['record_type', 'record_id', 'field'],
                TableName::namedIndex('frontend_authoring_field_revisions', 'frontend_authoring_field_revisions_identity_unique'),
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve('frontend_authoring_field_revisions'));
    }
};
