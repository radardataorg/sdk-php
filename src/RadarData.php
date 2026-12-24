<?php

namespace RadarData;

use RadarData\Recursos\Analises;
use RadarData\Recursos\Catalogo;
use RadarData\Recursos\Cep;
use RadarData\Recursos\Certificados;
use RadarData\Recursos\Consultas;
use RadarData\Recursos\Documentos;
use RadarData\Recursos\Eventos;
use RadarData\Recursos\Fluxos;
use RadarData\Recursos\Links;
use RadarData\Recursos\Mensagens;
use RadarData\Recursos\MonitoramentosJudiciais;
use RadarData\Recursos\Operacoes;
use RadarData\Recursos\Verify;
use RadarData\Recursos\Webhooks;

/**
 * Ponto de entrada do SDK.
 *
 *     $radar = new RadarData('seu-token');
 *     $saldo = $radar->catalogo()->saldo();
 *     $sessao = $radar->verify()->criarSessao('kyc-cnpj', ['cnpj' => '...']);
 *     $endereco = (new RadarData())->cep()->buscar('01001-000'); // gratuito, sem token
 *
 * O token e o de API, criado no painel, e NAO o de sessao do painel. Ele
 * carrega escopos: uma chamada fora do escopo do token volta
 * `RadarData\Erros\SemEscopo`, e isso e proposital, para um token de
 * servidor nao poder redirecionar os seus webhooks.
 */
class RadarData
{
    private readonly Transporte $transporte;

    /** Sem token, só o que é gratuito funciona (`cep()`); o resto volta `NaoAutenticado`. */
    public function __construct(string|Configuracao $tokenOuConfig = '')
    {
        $config = $tokenOuConfig instanceof Configuracao
            ? $tokenOuConfig
            : new Configuracao(token: $tokenOuConfig);

        $this->transporte = new Transporte($config);
    }

    public function catalogo(): Catalogo
    {
        return new Catalogo($this->transporte);
    }

    public function consultas(): Consultas
    {
        return new Consultas($this->transporte);
    }

    public function verify(): Verify
    {
        return new Verify($this->transporte);
    }

    public function analises(): Analises
    {
        return new Analises($this->transporte);
    }

    /** Documentos que entram numa analise, enviados antes dela. Escopo `analises`. */
    public function documentos(): Documentos
    {
        return new Documentos($this->transporte);
    }

    /** Monitoramento judicial, cobrado por ciclo de 30 dias. Escopo `consultas`. */
    /** Certificado digital da empresa, para os autos do processo. Escopo `certificados`, so do ADMIN. */
    public function certificados(): Certificados
    {
        return new Certificados($this->transporte);
    }

    public function monitoramentosJudiciais(): MonitoramentosJudiciais
    {
        return new MonitoramentosJudiciais($this->transporte);
    }

    /** Seus proprios fluxos de analise, provisionados por codigo. Escopo `fluxos`. */
    public function fluxos(): Fluxos
    {
        return new Fluxos($this->transporte);
    }

    /** Gatilho por evento: seu sistema conta o que aconteceu e as analises acordam. Escopo `analises`. */
    public function eventos(): Eventos
    {
        return new Eventos($this->transporte);
    }

    /** Registro de operacao para o COAF (factoring). Escopo `analises`. */
    public function operacoes(): Operacoes
    {
        return new Operacoes($this->transporte);
    }

    /** SMS e WhatsApp no mesmo metodo (`canal`), com os modelos do WhatsApp. Escopo `mensagens`; escrever modelo pede `modelos`. */
    public function mensagens(): Mensagens
    {
        return new Mensagens($this->transporte);
    }

    /** Link curto avulso no encurt.cc, cobrado por link. Escopo `mensagens` e o servico de links curtos liberado na conta. */
    public function links(): Links
    {
        return new Links($this->transporte);
    }

    /** CEP gratuito. Não precisa de token nem gasta saldo. */
    public function cep(): Cep
    {
        return new Cep($this->transporte);
    }

    public function webhooks(): Webhooks
    {
        return new Webhooks($this->transporte);
    }
}
