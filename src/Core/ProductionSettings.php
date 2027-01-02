<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

use Taxmod\Core\Renderer\DecimalText;

/**
 * The settings of «Produktion» (D-1305): how many days a build for a customer may take, per sales channel; the hourly wage and
 * the set-up time per order of the price (D-1425); the consumables per solder joint with a minimum per board and what they cover
 * (Stefan 06.12.2026: solder, flux, power, tip wear — priced flat, not listed one by one).
 *
 * @see /mnt/project-files/taxmod-fertigung/spezifikation-fertigungsprozess.md §8b
 */
final class ProductionSettings
{
    /** His word 2026-11-11: «in der Regel sind das zwei Tage Fertigung für Kunden» — eBay 2 days until he sets otherwise. */
    public const DEFAULT_DEADLINES = ['eBay' => 2];
    /** His words 17.11. 21:41/21:43: «sagen wir hier mal 15€ soll anpassbar sein», «bereitstellung halbe stunde pro produktion». */
    public const DEFAULT_WAGE  = 15.0;
    public const DEFAULT_SETUP = 0.5;
    /** His word 06.12.2026: «passt so» to 1 ct per solder joint, at least 0,50 € per board. */
    public const DEFAULT_JOINT_RATE = 0.01;
    public const DEFAULT_JOINT_MINIMUM = 0.50;
    public const DEFAULT_CONSUMABLES = 'Lötzinn, Flussmittel, Entlötlitze, Reiniger, Strom, Spitzenabnutzung';
    /** Stefan 13.12.2026: «Planung überspringen», switchable, on by default — the new-order dialog already sets everything. */
    public const DEFAULT_SKIP_PLANNING = true;
    /** Stefan 27.12.2026: «Löschen» puts back what the order moved into its container only when switched on — off by default. */
    public const DEFAULT_CLEAR_ON_DELETE = false;
    /** Stefan 02.01.2027 (card): «bei der Bestellung … eine halbe Stunde draufschlagen. Arbeitslohn.» — once per order of bare boards. */
    public const DEFAULT_BOARD_ORDER_HOURS = 0.5;

    /**
     * @param array<string, int> $deadlines channel → days
     * @param int $label D-1397: the label template a produced board is printed on when neither material nor group name one; 0 none
     * @param float $wage EUR per hour
     * @param float $setupHours hours per order
     * @param float $jointRate EUR per solder joint
     * @param float $jointMinimum EUR per board at least, when it has any joint
     * @param string $consumables what the flat rate covers, in words
     * @param bool $skipPlanning a new order starts in «Bereitstellung» instead of «Planung»
     * @param bool $clearOnDelete deleting an order cancels its open picks first, so their parts go back to their places
     * @param float $boardOrderHours hours of work per purchase order holding bare boards, spread over its boards (0: none)
     */
    private function __construct(
        public readonly array $deadlines,
        public readonly int $label = 0,
        public readonly float $wage = self::DEFAULT_WAGE,
        public readonly float $setupHours = self::DEFAULT_SETUP,
        public readonly float $jointRate = self::DEFAULT_JOINT_RATE,
        public readonly float $jointMinimum = self::DEFAULT_JOINT_MINIMUM,
        public readonly string $consumables = self::DEFAULT_CONSUMABLES,
        public readonly bool $skipPlanning = self::DEFAULT_SKIP_PLANNING,
        public readonly bool $clearOnDelete = self::DEFAULT_CLEAR_ON_DELETE,
        public readonly float $boardOrderHours = self::DEFAULT_BOARD_ORDER_HOURS,
    ) {
    }

    /** @param array<mixed> $stored the option as saved; empty gives the defaults */
    public static function fromArray(array $stored): self
    {
        return new self(
            isset($stored['deadlines']) && is_array($stored['deadlines']) ? self::clean($stored['deadlines']) : self::DEFAULT_DEADLINES,
            is_numeric($stored['label'] ?? null) ? max(0, (int) $stored['label']) : 0,
            is_numeric($stored['wage'] ?? null) && (float) $stored['wage'] >= 0 ? (float) $stored['wage'] : self::DEFAULT_WAGE,
            is_numeric($stored['setup'] ?? null) && (float) $stored['setup'] >= 0 ? (float) $stored['setup'] : self::DEFAULT_SETUP,
            is_numeric($stored['joint_rate'] ?? null) && (float) $stored['joint_rate'] >= 0 ? (float) $stored['joint_rate'] : self::DEFAULT_JOINT_RATE,
            is_numeric($stored['joint_minimum'] ?? null) && (float) $stored['joint_minimum'] >= 0 ? (float) $stored['joint_minimum'] : self::DEFAULT_JOINT_MINIMUM,
            is_string($stored['consumables'] ?? null) ? trim($stored['consumables']) : self::DEFAULT_CONSUMABLES,
            isset($stored['skip_planning']) ? (bool) $stored['skip_planning'] : self::DEFAULT_SKIP_PLANNING,
            isset($stored['clear_on_delete']) ? (bool) $stored['clear_on_delete'] : self::DEFAULT_CLEAR_ON_DELETE,
            is_numeric($stored['board_order'] ?? null) && (float) $stored['board_order'] >= 0 ? (float) $stored['board_order'] : self::DEFAULT_BOARD_ORDER_HOURS,
        );
    }

    /**
     * From the rows of the form: a channel left empty drops its row, days must be a whole number from 0.
     *
     * @param list<string> $channels
     * @param list<string> $days
     */
    public static function fromRows(array $channels, array $days, int $label = 0, string $wage = '', string $setup = '', string $jointRate = '', string $jointMinimum = '', ?string $consumables = null, bool $skipPlanning = self::DEFAULT_SKIP_PLANNING, bool $clearOnDelete = self::DEFAULT_CLEAR_ON_DELETE, string $boardOrder = ''): self
    {
        $out = [];

        foreach ($channels as $i => $channel) {
            $channel = trim($channel);
            $value   = trim((string) ($days[$i] ?? ''));

            if ($channel === '') {
                continue;
            }

            if (preg_match('/^\d+$/', $value) !== 1) {
                throw ManufacturingError::deadlineNotWhole($channel, $value);
            }

            $out[$channel] = (int) $value;
        }

        return new self($out, max(0, $label), self::amount('wage', $wage, self::DEFAULT_WAGE), self::amount('setup', $setup, self::DEFAULT_SETUP),
            self::amount('joint_rate', $jointRate, self::DEFAULT_JOINT_RATE), self::amount('joint_minimum', $jointMinimum, self::DEFAULT_JOINT_MINIMUM),
            $consumables === null ? self::DEFAULT_CONSUMABLES : trim($consumables), $skipPlanning, $clearOnDelete,
            self::amount('board_order', $boardOrder, self::DEFAULT_BOARD_ORDER_HOURS));
    }

    /** @return array{deadlines: array<string, int>, label: int, wage: float, setup: float, joint_rate: float, joint_minimum: float, consumables: string, skip_planning: bool, clear_on_delete: bool, board_order: float} */
    public function toArray(): array
    {
        return ['deadlines' => $this->deadlines, 'label' => $this->label, 'wage' => $this->wage, 'setup' => $this->setupHours,
            'joint_rate' => $this->jointRate, 'joint_minimum' => $this->jointMinimum, 'consumables' => $this->consumables, 'skip_planning' => $this->skipPlanning,
            'clear_on_delete' => $this->clearOnDelete, 'board_order' => $this->boardOrderHours];
    }

    /**
     * The flat consumables of one board: joints × rate, at least the minimum; a board without joints (a kit) costs none.
     *
     * @return array{joints: int, rate: float, minimum: float, amount: float}|null
     */
    public function consumablesFor(int $joints): ?array
    {
        if ($joints <= 0) {
            return null;
        }

        return ['joints' => $joints, 'rate' => $this->jointRate, 'minimum' => $this->jointMinimum, 'amount' => round(max($joints * $this->jointRate, $this->jointMinimum), 4)];
    }

    /** A decimal with comma or point, from 0; empty keeps the default. */
    private static function amount(string $name, string $value, float $default): float
    {
        $typed = DecimalText::typed($value);

        if ($typed === null && trim($value) === '') {
            return $default;
        }

        if ($typed === null || (float) $typed < 0.0) {
            throw ManufacturingError::notAnAmount($name, $value);
        }

        return (float) $typed;
    }

    /**
     * @param array<mixed> $raw
     * @return array<string, int>
     */
    private static function clean(array $raw): array
    {
        $out = [];

        foreach ($raw as $channel => $days) {
            if (is_string($channel) && trim($channel) !== '' && is_numeric($days) && (int) $days >= 0) {
                $out[trim($channel)] = (int) $days;
            }
        }

        return $out;
    }
}
