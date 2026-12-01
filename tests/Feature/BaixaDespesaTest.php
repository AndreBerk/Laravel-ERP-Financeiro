<?php

namespace Tests\Feature;

use App\Models\BaixaDespesa;
use App\Models\PoteDespesa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Baixa manual pelo painel do DRE (dados fictícios). A despesa original não pode mudar. */
class BaixaDespesaTest extends TestCase
{
    use RefreshDatabase;

    public function test_registra_baixa_sem_alterar_a_despesa_e_substitui_a_anterior(): void
    {
        $user = User::factory()->create();
        $d = PoteDespesa::create(['mes' => 12, 'ano' => 2026, 'descricao' => 'Energia', 'valor' => 2403.69,
            'data_despesa' => '2026-12-03', 'recorrencia' => 'fixa']);
        $antes = $d->fresh()->getAttributes();

        $this->actingAs($user)->post(route('dre.baixa.salvar'), [
            'pote_despesa_id' => $d->id, 'data_pagamento' => '2026-12-05', 'valor_pago' => '2.450,00',
        ])->assertRedirect(route('dre.index', ['mes' => 12, 'ano' => 2026]));

        $b = BaixaDespesa::firstOrFail();
        $this->assertEqualsWithDelta(2450.00, (float) $b->valor_pago, 0.001);
        $this->assertSame('2026-12-05', $b->data_pagamento->toDateString());
        $this->assertSame([12, 2026], [(int) $b->mes_referencia, (int) $b->ano_referencia]);
        $this->assertSame($antes, $d->fresh()->getAttributes());                  // potes_despesas intacta

        // nova baixa da mesma despesa corrige a anterior (uma baixa por despesa)
        $this->actingAs($user)->post(route('dre.baixa.salvar'), [
            'pote_despesa_id' => $d->id, 'data_pagamento' => '2026-12-06', 'valor_pago' => '2440',
        ]);
        $this->assertSame(1, BaixaDespesa::count());
        $this->assertEqualsWithDelta(2440.00, (float) BaixaDespesa::first()->valor_pago, 0.001);

        $this->actingAs($user)->delete(route('dre.baixa.excluir', BaixaDespesa::first()));
        $this->assertSame(0, BaixaDespesa::count());
        $this->assertSame($antes, $d->fresh()->getAttributes());
    }

    public function test_rejeita_dados_invalidos(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('dre.baixa.salvar'), [
            'pote_despesa_id' => 999, 'data_pagamento' => 'ontem', 'valor_pago' => '0',
        ])->assertSessionHasErrors(['pote_despesa_id', 'data_pagamento', 'valor_pago']);
        $this->assertSame(0, BaixaDespesa::count());
    }
}
