<?php

namespace Platform\Forecast\Tools;

use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Contracts\ToolResult;
use Platform\Forecast\Services\PlanService;
use Platform\Forecast\Tools\Concerns\ResolvesContext;

class CreatePlanTypeTool implements ToolContract, ToolMetadataContract
{
    use ResolvesContext;

    public function getName(): string
    {
        return 'forecast.plan_type.POST';
    }

    public function getDescription(): string
    {
        return 'POST /plan-types – Erstellt einen Planungs-Typ (Vorlage) inkl. Zeilen. '
            .'Parameter: name (required), key (required, stabiler Schlüssel), description, rows. '
            .'Jede Zeile: {key, label, kind[input|formula], unit (Code z.B. EUR/H/FTE/PCS/PCT), '
            .'direction[income|expense|neutral], config, order}. '
            .'Formula-Zeilen (read-only, aggregieren andere Zeilen) brauchen config: '
            .'{agg: sum|net|avg|median|min|max|count|product|cumulative, sources: [...]}. '
            .'sources-Einträge: "rowKey" (String = Zeile DERSELBEN Planung) ODER '
            .'{row_key, plan_uuid, weight?} für einen CROSS-PLAN-Verweis auf eine Zeile einer ANDEREN '
            .'Planung (Konsolidierung/Drill-down, Zeile→Zeile bucket-gleich). Verweise nachträglich '
            .'ändern: forecast.row.sources.PUT. '
            .'"net" = vorzeichenbehaftete Summe (income − expense). '
            .'"cumulative" = Fortschreibung/Roll-Forward: laufende Summe der signierten Quellen über die Zeit '
            .'(Schluss[t]=Schluss[t-1]+Netto[t]) — für Bestände wie Liquidität/Cash; Anfangsbestand = +Quelle am Start. '
            .'Rollt automatisch als Bestand (Schlusswert) auf.';
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'description' => 'Anzeigename des Typs.'],
                'key' => ['type' => 'string', 'description' => 'Stabiler Schlüssel (eindeutig je Team).'],
                'description' => ['type' => 'string'],
                'rows' => [
                    'type' => 'array',
                    'description' => 'Zeilen der Vorlage.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'key' => ['type' => 'string'],
                            'label' => ['type' => 'string'],
                            'kind' => ['type' => 'string', 'enum' => ['input', 'formula', 'sum', 'percent', 'reference']],
                            'unit' => ['type' => 'string', 'description' => 'Einheit-Code: EUR, KEUR, H, MIN, FTE, PCS, PCT (berechnetes %, Wert 0–100), FAKTOR (eingegebener Anteil 0–1, Anzeige als %, wird multipliziert nicht summiert).'],
                            'direction' => ['type' => 'string', 'enum' => ['income', 'expense', 'neutral']],
                            'section' => ['type' => 'string', 'description' => 'Optionale Sektion (Zeilen-Gruppe), z. B. "Umsatzerlöse". Aufeinanderfolgende Zeilen gleicher Sektion werden gruppiert.'],
                            'quote_basis' => ['type' => 'string', 'description' => 'Optional: Key einer Referenz-Zeile; zeigt bei „Anteil %" die Quote Betrag ÷ Referenz (z. B. Kostenzeile ÷ "gesamtleistung.betrag").'],
                            'time_agg' => ['type' => 'string', 'enum' => ['flow', 'stock', 'stock_open', 'avg', 'recompute', 'wavg'], 'description' => 'Zeit-Aggregation: flow (Default, summiert über die Zeit — Umsatz/Kosten) · stock (Bestand, Schlusswert = jüngster Teilzeitraum — Personal/Bestand/Cash/Schulden; Q1=März, nicht Σ) · stock_open (Eröffnungswert) · avg (Durchschnitt) · wavg (gewichteter Ø über die Zeit, braucht weight_by — z. B. Ø-Preis gewichtet nach Menge: Jahr = Σ(Preis×Menge)÷Σ(Menge)). '
                                .'Bei Ausdruck-Zeilen (config.expr): flow/avg/stock rechnen NUR auf der feinsten Ebene und rollen hoch (z. B. Staffel-Provision: Jahr = Σ der Monats-Provisionen). recompute = Ausdruck auf JEDER Ebene neu rechnen — richtig für Quoten/Margen (Jahres-Marge = Jahr-DB ÷ Jahr-Umsatz).'],
                            'weight_by' => ['type' => 'string', 'description' => 'Nur bei time_agg=wavg: row_key der Gewichts-Zeile (z. B. "menge"), nach der über die Zeit gemittelt wird.'],
                            'config' => ['type' => 'object', 'description' => 'Bei formula ENTWEDER {agg, sources} ODER {expr}. '
                                .'sources: Liste aus "rowKey" (selbe Planung) oder {row_key, plan_uuid, weight?} (Cross-Plan-Verweis auf eine andere Planung; nachträglich via forecast.row.sources.PUT). '
                                .'expr = freie Ausdruck-Formel je Bucket, Referenzen auf andere Zeilen als [row.key]: '
                                .'z. B. "[preis] * [menge] - [rabatt]" oder "IF([umsatz] > 100000, [umsatz]*0.1, [umsatz]*0.05)". '
                                .'Operatoren + - * / % > < >= <= == != && || ! und ?: · Funktionen IF, MIN, MAX, SUM, ABS, ROUND, FLOOR, CEIL, CLAMP. '
                                .'Referenzierte Zeilen sollten vorher definiert sein (Auswertung in Zeilen-Reihenfolge).'],
                            'order' => ['type' => 'integer'],
                        ],
                        'required' => ['key'],
                    ],
                ],
            ],
            'required' => ['name', 'key'],
        ];
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        try {
            $teamId = $this->teamId($context);
            if (! $teamId) {
                return ToolResult::error('Kein Team im Kontext.', 'TEAM_REQUIRED');
            }
            if (empty($arguments['name']) || empty($arguments['key'])) {
                return ToolResult::error('name und key sind erforderlich.', 'VALIDATION_ERROR');
            }

            $type = (new PlanService())->createType(
                $teamId,
                $this->userId($context),
                (string) $arguments['name'],
                (string) $arguments['key'],
                $arguments['rows'] ?? [],
                $arguments['description'] ?? null,
                $arguments['config'] ?? null,
            );

            return ToolResult::success([
                'uuid' => $type->uuid,
                'name' => $type->name,
                'key' => $type->key,
                'rows' => $type->rows()->orderBy('order')->get(['key', 'label', 'kind'])->toArray(),
            ]);
        } catch (\Throwable $e) {
            return ToolResult::error('Fehler beim Anlegen des Typs: '.$e->getMessage(), 'EXECUTION_ERROR');
        }
    }

    public function getMetadata(): array
    {
        return [
            'category' => 'action',
            'tags' => ['forecast', 'plan_type', 'create'],
            'read_only' => false,
            'requires_team' => true,
            'risk_level' => 'write',
            'dry_run' => 'transactional',
        ];
    }
}
