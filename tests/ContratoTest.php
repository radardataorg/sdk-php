<?php

namespace RadarData\Testes;

use PHPUnit\Framework\TestCase;
use RadarData\Configuracao;
use RadarData\Erros\EntradaInvalida;
use RadarData\Erros\NaoEncontrado;
use RadarData\RadarData;

/**
 * Contrato contra uma api de verdade (D-0130). Os outros testes usam respostas falsas, e
 * foi assim que `decidir()` mandou o campo errado sem ninguem ver. Roda so com as duas
 * variaveis, e com token de SANDBOX: nada gasta saldo nem manda mensagem. A empresa do token
 * precisa do WhatsApp e do Messenger liberados no catalogo.
 *
 *   RADARDATA_CONTRATO_BASE=http://127.0.0.1:8765/api/v2 RADARDATA_CONTRATO_TOKEN=... vendor/bin/phpunit tests/ContratoTest.php
 */
class ContratoTest extends TestCase
{
    private RadarData $radar;

    protected function setUp(): void
    {
        $base = getenv('RADARDATA_CONTRATO_BASE');
        $token = getenv('RADARDATA_CONTRATO_TOKEN');
        if (! $base || ! $token) {
            $this->markTestSkipped('Sem RADARDATA_CONTRATO_BASE e RADARDATA_CONTRATO_TOKEN.');
        }
        // So contra api local: com token de producao, o envio de SMS sairia de verdade e seria cobrado.
        if (! preg_match('#^https?://(127\.0\.0\.1|localhost|[a-z0-9.-]+\.local)(:\d+)?/#', $base)) {
            $this->fail("RADARDATA_CONTRATO_BASE precisa ser local, e veio {$base}.");
        }
        $this->radar = new RadarData(new Configuracao(token: $token, base: $base, tentativas: 1));
    }

    public function test_mensagens_envia_em_sandbox_repete_pela_chave_lista_e_mostra(): void
    {
        $chave = 'contrato-php-'.time();
        $r = $this->radar->mensagens()->enviar('+5511900000000', 'Contrato do SDK: ação', $chave);
        $this->assertTrue($r['meta']['sandbox']);
        $this->assertSame('aceita', $r['mensagem']['status']);

        $this->assertSame($r['mensagem']['id'], $this->radar->mensagens()->enviar('+5511900000000', 'Contrato do SDK: ação', $chave)['mensagem']['id']);
        $this->assertContains($r['mensagem']['id'], array_column($this->radar->mensagens()->listar(1, 5)['data'], 'id'));
        $this->assertSame('Contrato do SDK: acao', $this->radar->mensagens()->obter($r['mensagem']['id'])['texto']);
    }

    public function test_emoji_volta_texto_invalido(): void
    {
        $this->expectException(EntradaInvalida::class);
        $this->radar->mensagens()->enviar('+5511900000000', "oi \u{1F600}");
    }

    public function test_consulta_que_nao_existe_volta_nao_encontrado(): void
    {
        $this->expectException(NaoEncontrado::class);
        $this->radar->consultas()->resultado('0000000000000000');
    }

    public function test_fluxos_lista(): void
    {
        $this->assertIsArray($this->radar->fluxos()->listar());
    }

    public function test_operacoes_lista(): void
    {
        $this->assertIsArray($this->radar->operacoes()->listar(1, 5)['data']);
    }

    public function test_evento_sem_gatilho_e_aceito(): void
    {
        $r = $this->radar->eventos()->enviar('contrato.teste', 'contrato-php-evt-'.microtime(true), ['x' => 1]);
        $this->assertSame([], $r['data']['analises']);
    }

    public function test_messenger_texto_com_etiqueta_em_sandbox_e_de_graca(): void
    {
        $r = $this->radar->mensagens()->enviar('24718302957461803', 'Contrato do SDK', canal: 'messenger', etiqueta: 'atendimento_humano');
        $this->assertTrue($r['meta']['sandbox']);
        $this->assertSame(0, $r['meta']['preco']);
        $this->assertSame('messenger', $r['mensagem']['canal']);
        $this->assertArrayHasKey('conexao', $r['mensagem']);
    }

    public function test_whatsapp_lista_os_numeros_e_o_de_outra_conta_nao_e_encontrado(): void
    {
        $numeros = $this->radar->mensagens()->numeros();
        $this->assertIsArray($numeros);
        foreach ($numeros as $n) {
            $this->assertSame('whatsapp', $n['canal']);
            foreach (['id', 'numero', 'status', 'principal', 'qualidade', 'limite', 'vazao', 'nome_status', 'situacao_conta', 'atualizado_em'] as $campo) {
                $this->assertArrayHasKey($campo, $n);
            }
            $this->assertArrayNotHasKey('waba_id', $n);
            $this->assertArrayNotHasKey('phone_number_id', $n);
            $this->assertSame($n['id'], $this->radar->mensagens()->numero($n['id'])['id']);
        }

        try {
            $this->radar->mensagens()->numero(str_repeat('0', 24));
            $this->fail('deveria lancar');
        } catch (NaoEncontrado $e) {
            $this->assertSame('nao_encontrado', $e->codigo);
        }
    }

    public function test_whatsapp_modelo_em_sandbox(): void
    {
        $r = $this->radar->mensagens()->enviar('+5511900000000', null, null, 'whatsapp', null, ['nome' => 'contrato_teste', 'parametros' => ['a']]);
        $this->assertTrue($r['meta']['sandbox']);
        $this->assertSame('whatsapp', $r['mensagem']['canal']);
    }
}
