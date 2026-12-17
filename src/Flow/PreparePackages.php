<?php

namespace BundlePackFlow\Flow;

use BundlePackFlow\Services\PackagePlanner;
use BundlePackFlow\Services\PackageWriter;
use Plenty\Modules\Flow\Models\Filter;
use Plenty\Modules\Flow\Models\Output;
use Plenty\Modules\Flow\StepActions\Definitions\Models\Plugin\PluginFlowStepActionDefinition;
use Plenty\Modules\Order\Contracts\OrderRepositoryContract;
use Plenty\Plugin\ConfigRepository;

class PreparePackages extends PluginFlowStepActionDefinition
{
    public function getIdentifier(): string
    {
        return 'BundlePackFlow::preparePackages';
    }

    public function getName(): string
    {
        return 'Versandpakete aus Bundle-Köpfen setzen';
    }

    public function getPluginName(): string
    {
        return 'BundlePackFlow';
    }

    public function getIcon(): string
    {
        return 'local_shipping';
    }

    public function getPathIcon(): string
    {
        return 'local_shipping';
    }

    public function getDescription(): string
    {
        return 'Prüft Bundle-Köpfe in Aufträgen, Lieferaufträgen und Gewährleistungen vor der Versandanmeldung. Im Prüflauf endet der Zweig hier.';
    }

    public function getTooltip(): string
    {
        return 'Packstücke je Bundle × Bestellmenge. Schreibmodus in der Plugin-Konfiguration aktivieren.';
    }

    public function getAIDescription(): string
    {
        return 'Prepare shipping packages before carrier registration using bundle parent packingUnits and ordered quantity. Preview stops the branch.';
    }

    public function getUIConfigFields(): array
    {
        return [];
    }

    public function performTask(array $inputs, array $configFields, ?Filter $filter = null, array $extraParams = []): array
    {
        $config = pluginApp(ConfigRepository::class);
        $write = in_array($config->get('BundlePackFlow.shipping.write', false), [true, 1, '1', 'true'], true);
        $split = in_array($config->get('BundlePackFlow.shipping.split', false), [true, 1, '1', 'true'], true);
        $template = $config->get('BundlePackFlow.shipping.packageId', 0);
        $grams = $config->get('BundlePackFlow.shipping.maxGrams', 30000);
        $grossLimit = $config->get('BundlePackFlow.shipping.grossGrams', 0);
        $limit = $config->get('BundlePackFlow.shipping.limit', 100);
        $singleBundleIds = (string) $config->get('BundlePackFlow.shipping.singleBundleIds', '');
        $orders = pluginApp(OrderRepositoryContract::class);
        $planner = pluginApp(PackagePlanner::class);
        $writer = pluginApp(PackageWriter::class);
        $flow = $extraParams['flowName'] ?? '';
        $workflow = $extraParams['workflowName'] ?? null;
        $type = $this->getObjectType();
        $outputs = [];
        $seen = [];
        $cache = [];

        foreach ($inputs[$type] ?? [] as $input) {
            $id = (int) $input->value;
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            try {
                if ($id < 1 || (string) $id !== (string) $input->value) {
                    throw new \RuntimeException('Ungültige Auftrags-ID.');
                }
                $order = $orders->findById($id, ['orderItems.references', 'dates']);
                if (!$order || (int) $order->id !== $id) {
                    throw new \RuntimeException('Auftrag nicht gefunden.');
                }
                $orderData = $order->toArray();
                $plan = $planner->plan($orderData, $grams, $limit, $cache, $singleBundleIds);
                $message = 'Keine Bundle-Positionen. Auftrag unverändert.';
                if ($plan) {
                    if (!is_numeric($grossLimit) || (int) $grossLimit < 0 || (float) $grossLimit !== (float) (int) $grossLimit) {
                        throw new \RuntimeException('Gesamtgewichtslimit in ganzen Gramm ab 0 konfigurieren.');
                    }
                    $max = (int) $grossLimit > 0 ? (int) $grossLimit : (int) $grams;
                    $message = ((int) $orderData['typeId'] === 5 ? 'Gewährleistung. ' : '')
                        . $writer->apply($id, $plan, $template, $write, $orderData, $split, $max)
                        . ' ' . $plan['heads'] . '.';
                }
                $this->writeHistoryInfo($flow, $workflow, ($write ? '' : 'Prüflauf · ') . $message, ['orderId' => $id]);
                if ($write) {
                    $outputs[] = pluginApp(Output::class, ['name' => $type, 'value' => (string) $id]);
                }
            } catch (\Throwable $e) {
                $this->writeHistoryError($flow, $workflow, 'Auftrag ' . $id . ' gestoppt. ' . $e->getMessage(), ['orderId' => $id]);
            }
        }
        return $outputs;
    }
}
