<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinanceNfse\Service;

/**
 * LC 116 service list items offered by the issuer profile form. Data and search/normalization
 * rules ported from akaunting-nfse (Support/Lc116Catalog.php and Support/Lc116Code.php,
 * AGPL-3.0-or-later, 2026 LibreCode coop and contributors). It is the same partial list as
 * akaunting-nfse, not the complete annex of LC 116/2003: a code absent here may still be typed.
 */
final class Lc116Catalog {
    /** [code, display code, description] */
    private const ITEMS = [
        ['0101', '1.01', 'Analise e desenvolvimento de sistemas'],
        ['0102', '1.02', 'Programacao'],
        ['0103', '1.03', 'Processamento de dados e congeneres'],
        ['0104', '1.04', 'Elaboracao de programas de computadores, inclusive jogos eletronicos'],
        ['0105', '1.05', 'Licenciamento ou cessao de direito de uso de programas de computacao'],
        ['0106', '1.06', 'Assessoria e consultoria em informatica'],
        ['0107', '1.07', 'Suporte tecnico em informatica, inclusive instalacao, configuracao e manutencao'],
        ['0108', '1.08', 'Planejamento, confeccao, manutencao e atualizacao de paginas eletronicas'],
        ['0201', '2.01', 'Servicos de pesquisas e desenvolvimento de qualquer natureza'],
        ['0302', '3.02', 'Cessao de direito de uso de marcas e de sinais de propaganda'],
        ['0303', '3.03', 'Exploracao de saloes de festas e estruturas para eventos'],
        ['0304', '3.04', 'Locacao e compartilhamento de ferrovia, rodovia, postes, cabos e dutos'],
        ['0305', '3.05', 'Cessao de andaimes, palcos, coberturas e estruturas temporarias'],
        ['0401', '4.01', 'Medicina e biomedicina'],
        ['0402', '4.02', 'Analises clinicas e diagnosticos por imagem'],
        ['0403', '4.03', 'Hospitais, clinicas, laboratorios e congeneres'],
        ['0404', '4.04', 'Instrumentacao cirurgica'],
        ['0405', '4.05', 'Acupuntura'],
        ['0406', '4.06', 'Enfermagem, inclusive servicos auxiliares'],
        ['0407', '4.07', 'Servicos farmaceuticos'],
        ['0408', '4.08', 'Terapia ocupacional, fisioterapia e fonoaudiologia'],
        ['0409', '4.09', 'Terapias destinadas ao tratamento fisico, organico e mental'],
        ['0410', '4.10', 'Nutricao'],
        ['0411', '4.11', 'Obstetricia'],
        ['0412', '4.12', 'Odontologia'],
        ['0413', '4.13', 'Ortotica'],
        ['0414', '4.14', 'Proteses sob encomenda'],
        ['0415', '4.15', 'Psicanalise'],
        ['0416', '4.16', 'Psicologia'],
        ['0417', '4.17', 'Casas de repouso e recuperacao, creches e asilos'],
        ['0418', '4.18', 'Inseminacao artificial e fertilizacao in vitro'],
        ['0419', '4.19', 'Bancos de sangue, leite, pele, olhos, ovulos e semen'],
        ['0420', '4.20', 'Coleta de sangue, leite, tecidos, orgaos e materiais biologicos'],
        ['0421', '4.21', 'Unidade de atendimento, assistencia ou tratamento movel'],
        ['0422', '4.22', 'Planos de medicina de grupo ou individual e convenios'],
        ['0423', '4.23', 'Outros planos de saude por rede contratada ou credenciada'],
        ['0501', '5.01', 'Medicina veterinaria e zootecnia'],
        ['0601', '6.01', 'Barbearia, cabeleireiros, manicuros, pedicuros e congeneres'],
        ['0701', '7.01', 'Engenharia, agronomia, arquitetura, geologia, urbanismo e paisagismo'],
        ['0702', '7.02', 'Execucao de obras de construcao civil, hidraulica ou eletrica e semelhantes'],
        ['0801', '8.01', 'Ensino regular pre-escolar, fundamental, medio e superior'],
        ['0901', '9.01', 'Hospedagem de qualquer natureza em hoteis e congeneres'],
        ['1001', '10.01', 'Agenciamento, corretagem ou intermediacao de cambio, seguros e cartoes'],
        ['1101', '11.01', 'Guarda e estacionamento de veiculos, aeronaves e embarcacoes'],
        ['1201', '12.01', 'Espetaculos teatrais'],
        ['1302', '13.02', 'Fonografia ou gravacao de sons, inclusive dublagem e mixagem'],
        ['1401', '14.01', 'Lubrificacao, limpeza, revisao e manutencao de maquinas e veiculos'],
        ['1501', '15.01', 'Administracao de fundos, consorcios, cartoes e carteira de clientes'],
        ['1601', '16.01', 'Servicos de transporte de natureza municipal'],
        ['1701', '17.01', 'Assessoria ou consultoria de qualquer natureza'],
        ['1706', '17.06', 'Propaganda e publicidade'],
        ['1719', '17.19', 'Contabilidade, inclusive servicos tecnicos e auxiliares'],
        ['1801', '18.01', 'Regulacao de sinistros e avaliacao de riscos para seguros'],
        ['1901', '19.01', 'Distribuicao e venda de bilhetes e produtos de loteria'],
        ['2001', '20.01', 'Servicos portuarios e ferroportuarios'],
        ['2101', '21.01', 'Servicos de registros publicos, cartorarios e notariais'],
        ['2201', '22.01', 'Servicos de exploracao de rodovia'],
        ['2301', '23.01', 'Servicos de programacao e comunicacao visual'],
        ['2401', '24.01', 'Servicos de chaveiros, carimbos, placas e sinalizacao visual'],
        ['2501', '25.01', 'Funerais, aluguel de capela e servicos correlatos'],
        ['2601', '26.01', 'Coleta, remessa e entrega de correspondencias e valores'],
        ['2701', '27.01', 'Servicos de assistencia social'],
        ['2801', '28.01', 'Servicos de avaliacao de bens e servicos'],
        ['2901', '29.01', 'Servicos de biblioteconomia'],
        ['3001', '30.01', 'Servicos de biologia, biotecnologia e quimica'],
        ['3101', '31.01', 'Servicos tecnicos em edificacoes, eletronica e telecomunicacoes'],
        ['3201', '32.01', 'Servicos de desenhos tecnicos'],
        ['3301', '33.01', 'Servicos de desembaraco aduaneiro e despachantes'],
        ['3401', '34.01', 'Servicos de investigacoes particulares e detetives'],
        ['3501', '35.01', 'Servicos de reportagem, assessoria de imprensa e relacoes publicas'],
        ['3601', '36.01', 'Servicos de meteorologia'],
        ['3701', '37.01', 'Servicos de artistas, atletas, modelos e manequins'],
        ['3801', '38.01', 'Servicos de museologia'],
        ['3901', '39.01', 'Servicos de ourivesaria e lapidacao'],
        ['4001', '40.01', 'Servicos relativos a obras de arte sob encomenda'],
    ];

    /**
     * Canonical 4-digit code of a value such as '1.07', '01.07', '0107', '107' or 'lc:1.07 - ...';
     * '' when it is not an LC 116 item notation (Lc116Code::normalize).
     */
    public static function normalize(string $value): string {
        $input = trim($value);
        if (str_starts_with(strtolower($input), 'lc:')) {
            $input = substr($input, 3);
        }
        if (preg_match('/(?:^|\D)(\d{1,2})\s*\.\s*(\d{2})(?:\D|$)/u', $input, $m) === 1) {
            return str_pad($m[1], 2, '0', STR_PAD_LEFT) . $m[2];
        }
        if (preg_match('/^\d{4}$/D', $input) === 1) {
            return $input;
        }
        if (preg_match('/^[1-9]\d{2}$/D', $input) === 1) {
            return '0' . $input;
        }
        return '';
    }

    /**
     * Accent-insensitive search in code, display code and description; an empty query lists all.
     * `profileCode` is the NN.NN notation used by the issuer profile and drafts.
     * @return list<array{code:string,displayCode:string,profileCode:string,description:string,label:string}>
     */
    public static function search(string $query, int $limit = 200): array {
        $needle = self::fold($query);
        $out = [];
        foreach (self::ITEMS as [$code, $display, $description]) {
            if ($needle !== '' && !str_contains(self::fold($display . ' - ' . $description . ' ' . $code), $needle)) {
                continue;
            }
            $out[] = ['code' => $code, 'displayCode' => $display,
                'profileCode' => substr($code, 0, 2) . '.' . substr($code, 2, 2),
                'description' => $description, 'label' => $display . ' - ' . $description];
            if (count($out) >= max(1, $limit)) {
                break;
            }
        }
        return $out;
    }

    private static function fold(string $value): string {
        $v = strtr(mb_strtolower(trim($value), 'UTF-8'), [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e',
            'ë' => 'e', 'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o',
            'õ' => 'o', 'ö' => 'o', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ç' => 'c',
        ]);
        return trim((string)preg_replace('/[^a-z0-9]+/u', ' ', $v));
    }
}
