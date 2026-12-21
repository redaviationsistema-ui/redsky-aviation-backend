<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empty_leg_contract_documents', function (Blueprint $table): void {
            $table->string('document_name', 160)->nullable();
            $table->string('docusign_template_id', 120)->nullable();
            $table->string('signature_anchor', 120)->nullable();
            $table->foreignId('signer_user_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Empty Legs signing configuration is forward-only.');
    }
};
