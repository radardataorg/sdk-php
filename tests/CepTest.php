<?php

namespace RadarData\Testes;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RadarData\Configuracao;
use RadarData\Erros\EntradaInvalida;
use RadarData\Erros\ErroDoServidor;
use RadarData\Erros\FalhaDeRede;
use RadarData\Erros\MuitasTentativas;
use RadarData\RadarData;
use RadarData\Recursos\Cep;

/** CEP gratuito: sem token, fora da `/api/v2`, e 404 e resposta, nao erro. */
class CepTest extends TestCase
{
    private const SE = [
        'cep' => '01001-000', 'logradouro' => 'Praça da Sé', 'complemento' => 'lado ímpar', 'bairro' => 'Sé',
        'localidade' => 'São Paulo', 'uf' => 'SP', 'ibge' => '3550308',
    ];

    /** @var list<array{request: Request}> */
    private array $enviados = [];

    private function radar(array $respostas, string $token = '', string $base = 'https://api.exemplo/api/v2'): RadarData
    {
        $this->enviados = [];
        $pilha = HandlerStack::create(new MockHandler($respostas));
        $pilha->push(Middleware::history($this->enviados));

        return new RadarData(new Configuracao(
            token: $token,
            base: $base,
            http: new Client(['handler' => $pilha, 'base_uri' => $base.'/', 'http_errors' => false]),
        ));
    }

    public function test_busca_o_endereco_na_rota_publica_sem_token(): void
    {
        $e = $this->radar([new Response(200, [], json_encode(self::SE))], token: 'tok-de-teste')
            ->cep()->buscar('01001-000');

        $this->assertSame('Praça da Sé', $e->logradouro);
        $this->assertSame('3550308', $e->ibge);
        $this->assertSame(self::SE, $e->paraArray());

        $req = $this->enviados[0]['request'];
        $this->assertSame('GET', $req->getMethod());
        $this->assertSame('https://api.exemplo/api/cep/v1/01001000', (string) $req->getUri());
        $this->assertFalse($req->hasHeader('Authorization'));
        $this->assertStringStartsWith('radardata-sdk-php/', $req->getHeaderLine('User-Agent'));
    }

    public function test_funciona_sem_conta(): void
    {
        $radar = new RadarData;
        $this->assertInstanceOf(Cep::class, $radar->cep());
    }

    public function test_respeita_outra_base(): void
    {
        $this->radar([new Response(200, [], json_encode(self::SE))], base: 'https://minha.api/api/v2/')
            ->cep()->buscar('01001000');

        $this->assertSame('https://minha.api/api/cep/v1/01001000', (string) $this->enviados[0]['request']->getUri());
    }

    public function test_cep_que_nao_existe_volta_null(): void
    {
        $this->assertNull($this->radar([new Response(404, [], '{"error": true}')])->cep()->buscar('99999999'));
    }

    public function test_formato_invalido_nao_sai_para_a_rede(): void
    {
        $radar = $this->radar([]);

        foreach (['1234', '0100a1000', '00000-000', ''] as $cep) {
            try {
                $radar->cep()->buscar($cep);
                $this->fail("Aceitou {$cep}");
            } catch (EntradaInvalida $e) {
                $this->assertSame('cep_invalido', $e->codigo);
            }
        }
        $this->assertSame([], $this->enviados);
    }

    public function test_fontes_fora_do_ar_e_erro_do_servidor_e_nao_null(): void
    {
        $this->expectException(ErroDoServidor::class);
        $this->radar([new Response(503, ['Retry-After' => '60'], '{"error": true}')])->cep()->buscar('01001000');
    }

    public function test_limite_por_ip_vira_muitas_tentativas_sem_repetir(): void
    {
        try {
            $this->radar([new Response(429, ['Retry-After' => '30'], '{"error": true}')])->cep()->buscar('01001000');
            $this->fail('Não lançou');
        } catch (MuitasTentativas) {
            $this->assertCount(1, $this->enviados);
        }
    }

    public function test_sem_rede_e_falha_de_rede(): void
    {
        $this->expectException(FalhaDeRede::class);
        $this->radar([new ConnectException('sem rede', new Request('GET', 'x'))])->cep()->buscar('01001000');
    }
}
