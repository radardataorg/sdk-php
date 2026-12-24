<?php

namespace RadarData\Recursos;

use DateTimeInterface;
use RadarData\Transporte;

/**
 * Link curto avulso no encurt.cc, fora do envio de mensagem. Escopo `mensagens`, que NAO vem
 * ligado por padrao no token, e o servico de links curtos liberado na conta (fale com o
 * comercial). GASTA SALDO: cada link criado cobra o preco do link curto, R$ 0,02 de tabela
 * (`meta.preco_milesimos` = 20; `meta.preco` e o que saiu do saldo, em centavos).
 *
 * O mesmo endereco pedido de novo gera outro link e cobra de novo. A mesma chave de
 * idempotencia com o mesmo pedido devolve o mesmo link, sem cobrar: por isso o SDK manda uma
 * chave sempre (gera quando voce nao passa) e pode repetir em falha.
 *
 * Com token de teste (SANDBOX) o link e criado sem cobrar e abre uma pagina de teste, sem
 * redirecionar. Os cliques aparecem no painel, em Mensagens > Links.
 */
class Links
{
    public function __construct(private readonly Transporte $t) {}

    /**
     * Encurta `$url` (http ou https, endereco publico). Recusa IP, rede interna, usuario no
     * endereco, dominio com acento ou punycode e o proprio encurt.cc com `EntradaInvalida`,
     * codigo `url_invalida`, sem cobrar. Volta `link` (`id`, `codigo`, `url_curta`, `destino`,
     * `expira_em`, `criado_em`) e `meta` (`saldo`, `preco`, `preco_milesimos`, `sandbox`).
     *
     * @param  DateTimeInterface|string|null  $expiraEm  opcional, no futuro; string em ISO 8601
     * @return array{link: array<string, mixed>, meta: array<string, mixed>}
     */
    public function encurtar(string $url, DateTimeInterface|string|null $expiraEm = null, ?string $chaveIdempotencia = null): array
    {
        $corpo = ['url' => $url];
        if ($expiraEm instanceof DateTimeInterface) {
            $corpo['expira_em'] = $expiraEm->format(DATE_ATOM);
        } elseif ($expiraEm !== null && $expiraEm !== '') {
            $corpo['expira_em'] = $expiraEm;
        }

        $r = $this->t->pedir(
            'POST',
            'links',
            $corpo,
            chaveIdempotencia: $chaveIdempotencia ?: Consultas::chave(),
            envelope: true,
        );

        return ['link' => $r['data'] ?? [], 'meta' => $r['meta'] ?? []];
    }
}
