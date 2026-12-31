=== ML Gallery Migrator Pro ===
Contributors: mlopesdesign
Tags: nextgen, migration, gallery, photography, migrate
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.2.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Migra o acervo completo do NextGEN Gallery para o ML Gallery Pro. Motor em lotes, logs persistentes, conversão de shortcodes e cópia física de arquivos.

== Description ==

Este plugin é uma ferramenta profissional de migração projetada para mover todo o seu acervo do **NextGEN Gallery** para a estrutura moderna e otimizada do **ML Gallery Pro**.

Diferente de migrações simples, este utilitário realiza uma transferência em dois passos para garantir integridade total:
1. **Migração Física e Estrutural**: Copia arquivos, resolve miniaturas e reconstrói a relação entre Álbuns e Galerias no banco de dados.
2. **Conversão de Conteúdo**: Varre seus posts e páginas em busca de shortcodes NGG antigos, convertendo-os automaticamente para o formato nativo do ML Gallery Pro.

**Destaques:**
* **Motor em Lotes (AJAX)**: Processa grandes bibliotecas (milhares de imagens) sem estourar o limite de memória do servidor.
* **Logs em Tempo Real**: Acompanhe cada arquivo copiado e cada shortcode convertido.
* **Mapeamento Persistente**: Evita duplicidade se você precisar reiniciar a migração.
* **Internacionalização**: Suporte nativo para Português, Inglês e Espanhol.

== Installation ==

1. Certifique-se de que o **NextGEN Gallery** e o **ML Gallery Pro** estão instalados e ativos.
2. Envie a pasta `ml-gallery-migrator-pro` para o diretório `/wp-content/plugins/`.
3. Ative o plugin através do menu 'Plugins' no WordPress.
4. Acesse o menu **ML Migrator NGG** no painel administrativo para iniciar a análise.

== Frequently Asked Questions ==

= O que acontece com meus arquivos originais do NextGEN? =
Eles permanecem intactos: a migração só COPIA. No fim existe uma limpeza opcional, que só é liberada depois de conferir cada foto no destino, criar uma cópia de segurança compactada da pasta original e digitar uma palavra de confirmação.

= Posso interromper a migração no meio? =
Sim. O motor em lotes permite pausar ou cancelar a qualquer momento. Devido ao mapeamento de IDs, você pode retomar de onde parou sem duplicar imagens.

= Preciso manter este plugin após a migração? =
Não. Uma vez que todas as suas galerias e shortcodes foram convertidos para o ML Gallery Pro, você pode desativar e excluir este migrador.

== Screenshots ==

1. Dashboard principal com análise do acervo NextGEN.
2. Painel de controles e progresso em tempo real das etapas de migração.
3. Logs detalhados de cada operação realizada pelo motor.

== Changelog ==

= 1.2.3 =
* Contraste e legibilidade: texto de botoes, abas, listas, campos, foco e avisos sempre legivel (paleta ML).

= 1.2.2 =
* Avisos na tela (toasts) legiveis: sucesso em verde, erro em vermelho, texto com contraste.

= 1.2.1 =
* Acabamento do painel: os controles mostram os valores salvos na Configuração e a etiqueta da etapa só aparece durante a migração.

= 1.2.0 =
* Melhorias de segurança.
* Limpeza final em três etapas, para o NextGEN e o Photo Gallery: conferência foto a foto com relatório "X de X", cópia de segurança compactada da pasta original e palavra de confirmação.
* Photo Gallery: a migração agora vai até a última foto, encontra os arquivos da pasta do plugin e converte os shortcodes. Migrar as duas origens no mesmo site não mistura mais as fotos.
* Antes de migrar, o plugin confere se o ML Gallery Pro do site tem a estrutura necessária e avisa se faltar algo.
* Atualização com caminho reserva quando a hospedagem é recusada pelo GitHub. Licença não cai mais quando o servidor de licenças está fora do ar.
* Painel todo em português e nas cores ML Lopes Design.
* PHP mínimo: 8.1.

= 1.1.0 =
* Licenca pelo site tools.mlopesdesign.com.br (ML License Hub). Aceita tambem a chave do Pacote Agencia (todos os plugins ML em varios sites).
* Teste gratis de 30 dias por site. Quem ja usava o plugin recebe o teste automaticamente na primeira visita ao painel.
* Nova aba Licenca no painel: situacao, plano, validade, ativar chave, comecar teste, conferir agora, remover deste site.
* Sem teste ou licenca: ficam travados so iniciar/continuar a migracao, os reparos que copiam ou recriam itens e salvar a configuracao. As galerias ja migradas continuam no ar, a analise, os relatorios, os logs, pausar/cancelar e a limpeza continuam liberados, e nada e apagado.

= 1.0.69 =
* Atualizacoes passam a vir do repositorio publico mlopesdesign/ml-gallery-migrator-pro-releases (somente ZIPs).
* Atualizador: so o ZIP exato ml-gallery-migrator-pro-vX.Y.Z.zip (sem "qualquer ZIP" e sem zipball); "sem atualizacao" correto; icones.
* Atualizador: tambem roda no WP-Cron; falhas da API ficam 15 min em cache (antes a cada leitura do painel); changelog do modal escapado.
* Desinstalar remove de fato as tabelas do plugin (mlgmp_migration_log e mlgmp_id_map; antes a lista tinha nomes errados). Arquivos migrados em wp-content/ml-gallery/ continuam preservados.
* Inclui todo o trabalho das versoes 1.0.37 a 1.0.68 (antes so na pasta local), publicado no GitHub pela primeira vez.

= 1.0.50 =
* Reliability layer: added read-only source and destination snapshots for safer migration auditing.
* Reliability layer: added reconciliation summary, integrity status, and final integrity report in the native admin UI.
* UI: reliability reporting follows the existing ML Gallery Migrator Pro layout pattern without altering the migration engine.

= 1.0.40 =
* UI (Cleanup Card): lapidação visual final do bloco de limpeza do NGG com botão em linha própria, grade compacta de métricas e melhor equilíbrio comercial no painel.

= 1.0.36 =
* TEST: Release controlada para validação do motor de atualização automática. Sem mudanças no motor de migração.

= 1.0.27 =

= 1.0.25 =
* FIX (Responsive Safety): Refinamentos para narrowed admin viewports.
* FIX (Layout Resilience): Handled long translated labels in English and Spanish.
* UI: Graceful stacking for operational panels and hero area.
* i18n: Completed missing translation strings in admin diagnostics.

= 1.0.24 =
* WordPress Internationalization (i18n).
* Native support for Brazilian Portuguese (pt_BR), English (en_US), and Spanish (es_ES).
* Automated locale loading from `/languages` directory.

= 1.0.23 =
* FIX (UI Balance): Ajuste na paridade de altura das colunas operacionais (Controles e Progresso).

= 1.0.22 =
* FIX (UI Layout): Migração do painel operacional para largura total (Full-Width).

= 1.0.19 =
* FIX (Album Parity): Implementação de Passagem-Dupla (Two-Pass).
* FIX (Shortcodes): Conversão correta de quotes (ex: &quot;).
