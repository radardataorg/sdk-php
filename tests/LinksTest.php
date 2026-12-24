<?php

namespace RadarData\Testes;

use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RadarData\Configuracao;
use RadarData\Erros\EntradaInvalida;
use RadarData\Erros\NaoEncontrado;
use RadarData\Erros\SaldoInsuficiente;
use RadarData\RadarData;

/** Link curto avulso (`POST /v2/links`): manda a chave sempre, e repete com a mesma. */
class LinksTest extends TestCase
{
    /** @var list<array{request: Request}> */
    private array $enviados = [];

    private const LINK = ['id' => 'k3j9x0q2m5n8b1v4c7z6l0p2', 'codigo' => 'Hk3m9QaZ2p', 'url_curta' => 'https://encurt.cc/Hk3m9QaZ2p', 'destino' => 'https://loja.exemplo.com.br/pedido/48213', 'expira_em' => null, 'criado_em' => '2026-12-24T10:00:00-03:00'];

    private function radar(array $respostas): RadarData
    {
        $this->enviados = [];
        $pilha = HandlerStack::create(new MockHandler($respostas));
        $pilha->push(Middleware::history($this->enviados));

        return new RadarData(new Configuracao(
            token: 'tok',
            http: new Client(['handler' => $pilha, 'base_uri' => 'https://api.exemplo/api/v2/', 'http_errors' => false]),
        ));
    }

    public function test_encurta_com_a_chave_e_devolve_link_e_meta(): void
    {
        $r = $this->radar([new Response(201, [], json_encode(['data' => self::LINK, 'meta' => ['saldo' => 9998, 'preco' => 2, 'preco_milesimos' => 20, 'sandbox' => false]]))])
            ->links()->encurtar('https://loja.exemplo.com.br/pedido/48213', chaveIdempotencia: 'pedido-48213-link');

        $req = $this->enviados[0]['request'];
        $this->assertSame('POST', $req->getMethod());
        $this->assertSame('/api/v2/links', $req->getUri()->getPath());
        $this->assertSame('pedido-48213-link', $req->getHeaderLine('Idempotency-Key'));
        $this->assertSame(['url' => 'https://loja.exemplo.com.br/pedido/48213'], json_decode((string) $req->getBody(), true));
        $this->assertSame('https://encurt.cc/Hk3m9QaZ2p', $r['link']['url_curta']);
        $this->assertSame(2, $r['meta']['preco']);
        $this->assertSame(20, $r['meta']['preco_milesimos']);
    }

    public function test_expira_em_sai_em_iso_8601(): void
    {
        $quando = new DateTimeImmutable('2027-01-31 23:59:00', new DateTimeZone('America/Sao_Paulo'));
        $this->radar([new Response(201, [], json_encode(['data' => self::LINK, 'meta' => []]))])
            ->links()->encurtar('https://exemplo.com.br/x', $quando);

        $this->assertSame(['url' => 'https://exemplo.com.br/x', 'expira_em' => '2027-01-31T23:59:00-03:00'], json_decode((string) $this->enviados[0]['request']->getBody(), true));
    }

    public function test_sem_chave_gera_uma_e_repete_com_a_mesma_depois_de_503(): void
    {
        $r = $this->radar([
            new Response(503, [], json_encode(['error' => ['code' => 'erro_interno', 'message' => 'x']])),
            new Response(200, [], json_encode(['data' => self::LINK, 'meta' => []])),
        ])->links()->encurtar('https://exemplo.com.br/x');

        $this->assertCount(2, $this->enviados);
        $chave = $this->enviados[0]['request']->getHeaderLine('Idempotency-Key');
        $this->assertNotSame('', $chave);
        $this->assertSame($chave, $this->enviados[1]['request']->getHeaderLine('Idempotency-Key'));
        $this->assertSame('Hk3m9QaZ2p', $r['link']['codigo']);
    }

    public function test_endereco_recusado_volta_entrada_invalida_com_o_codigo(): void
    {
        try {
            $this->radar([new Response(422, [], json_encode(['error' => ['code' => 'url_invalida', 'message' => 'x']]))])
                ->links()->encurtar('http://127.0.0.1/admin');
            $this->fail('Devia recusar.');
        } catch (EntradaInvalida $e) {
            $this->assertSame('url_invalida', $e->codigo);
        }
    }

    public function test_sem_saldo_e_sem_o_servico_liberado(): void
    {
        $this->expectException(SaldoInsuficiente::class);
        try {
            $this->radar([new Response(404, [], json_encode(['error' => ['code' => 'servico_indisponivel', 'message' => 'x']]))])
                ->links()->encurtar('https://exemplo.com.br/x');
        } catch (NaoEncontrado $e) {
            $this->assertSame('servico_indisponivel', $e->codigo);
        }
        $this->radar([new Response(402, [], json_encode(['error' => ['code' => 'sem_saldo', 'message' => 'x']]))])
            ->links()->encurtar('https://exemplo.com.br/x');
    }
}
