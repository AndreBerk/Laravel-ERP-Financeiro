<?php

namespace Tests\Feature;

use App\Models\RecebivelMes;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Valor real a receber informado no painel do DRE (dados fictícios). */
class RecebivelMesTest extends TestCase
{
    use RefreshDatabase;

    public function test_salva_valor_em_formato_brasileiro_e_substitui_o_anterior(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('dre.recebivel.salvar'), ['mes' => 12, 'ano' => 2026, 'valor' => 'R$ 26.327,88'])
            ->assertRedirect(route('dre.index', ['mes' => 12, 'ano' => 2026]));
        $this->assertEqualsWithDelta(26327.88, (float) RecebivelMes::firstWhere(['mes' => 12, 'ano' => 2026])->valor, 0.001);

        $this->actingAs($user)->post(route('dre.recebivel.salvar'), ['mes' => 12, 'ano' => 2026, 'valor' => '1500.5']);
        $this->assertSame(1, RecebivelMes::count());
        $this->assertEqualsWithDelta(1500.50, (float) RecebivelMes::first()->valor, 0.001);
    }

    public function test_rejeita_valor_invalido_e_exclusao_volta_a_estimativa(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('dre.recebivel.salvar'), ['mes' => 12, 'ano' => 2026, 'valor' => 'abc'])
            ->assertSessionHasErrors('valor');
        $this->assertSame(0, RecebivelMes::count());

        RecebivelMes::create(['mes' => 12, 'ano' => 2026, 'valor' => 100]);
        $this->actingAs($user)->delete(route('dre.recebivel.excluir'), ['mes' => 12, 'ano' => 2026]);
        $this->assertSame(0, RecebivelMes::count());
    }
}
