<?php
// Psalm plugin for the taint run of local_catquizlab (#190 AK02). Loaded by psalm.xml as a plugin file (taint run
// only, see run.sh). Two rules the stub (moodle-taint.phpstub) cannot express:
//
// 1. The request parameters are a taint source per call, by their PARAM_ type. optional_param(), required_param() and
//    their _array forms are a source unless the type is written as one of the PARAM_ constants whose cleaned value
//    cannot carry an injection: a number, a boolean, or a restricted identifier without quotes, markup or spaces
//    (clean_param() reduces these to [0-9], true/false or a small set such as [a-zA-Z0-9_-]). PARAM_RAW, PARAM_TEXT,
//    PARAM_NOTAGS, PARAM_CLEANHTML, the URL and path types, and a type given as a variable stay a source for every
//    sink. clean_param() and clean_param_array() pass their value through (stub) and lose the taint for the same types.
//
// 2. A tainted object's dynamic property is tainted: Psalm carries taint to a declared property, not to a property of
//    stdClass, so $data = $form->get_data(); echo $data->name; would otherwise be missed.

namespace LocalCatquizlab\StaticAnalysis;

use Psalm\CodeLocation;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AddRemoveTaintsEvent;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\Plugin\EventHandler\RemoveTaintsInterface;
use Psalm\Type;
use Psalm\Type\TaintKindGroup;

/**
 * The rules; Psalm registers the hooks of each class in a plugin file.
 *
 * The syntax tree is read through the nodes' getType() names, not their classes: the Psalm PHAR carries PHP-Parser
 * under a prefixed namespace, so a plugin cannot name its classes.
 */
final class MoodleParamTaintPlugin implements AfterExpressionAnalysisInterface, RemoveTaintsInterface {
    /** The request parameter functions, and the position of their PARAM_ type. */
    private const SOURCES = [
        'optional_param' => 2,
        'required_param' => 1,
        'optional_param_array' => 2,
        'required_param_array' => 1,
    ];

    /** The cleaning functions, and the position of their PARAM_ type. */
    private const CLEANERS = [
        'clean_param' => 1,
        'clean_param_array' => 1,
    ];

    /** PARAM_ types whose cleaned value cannot carry an injection. */
    private const SAFE = [
        'PARAM_INT', 'PARAM_INTEGER', 'PARAM_FLOAT', 'PARAM_NUMBER', 'PARAM_LOCALISEDFLOAT', 'PARAM_BOOL',
        'PARAM_ALPHA', 'PARAM_ALPHAEXT', 'PARAM_ALPHANUM', 'PARAM_ALPHANUMEXT', 'PARAM_SEQUENCE', 'PARAM_SAFEDIR',
        'PARAM_PLUGIN', 'PARAM_COMPONENT', 'PARAM_AREA', 'PARAM_ACTION', 'PARAM_FORMAT', 'PARAM_THEME',
    ];

    public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool {
        $codebase = $event->getCodebase();
        $graph = $codebase->taint_flow_graph;
        if ($graph === null) {
            return null;
        }
        $expr = $event->getExpr();
        $source = $event->getStatementsSource();
        $types = $source->getNodeTypeProvider();
        $function = self::function_name($expr);
        if ($function !== null && isset(self::SOURCES[$function])) {
            if (self::safe_type($expr, self::SOURCES[$function])) {
                return null;
            }
            $location = new CodeLocation($source, $expr);
            $type = $types->getType($expr) ?? Type::getMixed();
            $types->setType($expr, $codebase->addTaintSource($type, 'moodle-request-param-' . $function . '-'
                . strtolower($location->file_name) . ':' . $location->raw_file_start, TaintKindGroup::ALL_INPUT,
                $location));

            return null;
        }
        if (in_array($expr->getType(), ['Expr_PropertyFetch', 'Expr_NullsafePropertyFetch'], true)) {
            $object = $types->getType($expr->var);
            if ($object === null || $object->parent_nodes === []) {
                return null;
            }
            $location = new CodeLocation($source, $expr);
            $node = DataFlowNode::getForAssignment('moodle-dynamic-property', $location);
            $graph->addNode($node);
            foreach ($object->parent_nodes as $parent) {
                $graph->addPath($parent, $node, 'property-fetch');
            }
            $type = $types->getType($expr) ?? Type::getMixed();
            $types->setType($expr, $type->addParentNodes([$node->id => $node]));
        }

        return null;
    }

    public static function removeTaints(AddRemoveTaintsEvent $event): array {
        $expr = $event->getExpr();
        $function = self::function_name($expr);
        if ($function === null || !isset(self::CLEANERS[$function]) || !self::safe_type($expr, self::CLEANERS[$function])) {
            return [];
        }

        return TaintKindGroup::ALL_INPUT;
    }

    /**
     * The lower-case name of a plain function call, or null.
     *
     * @param object $expr The expression (a PHP-Parser node).
     * @return string|null
     */
    private static function function_name(object $expr): ?string {
        if ($expr->getType() !== 'Expr_FuncCall' || !in_array($expr->name->getType(), ['Name', 'Name_FullyQualified'], true)) {
            return null;
        }

        return strtolower(ltrim($expr->name->toString(), '\\'));
    }

    /**
     * Whether the call's PARAM_ type is written as one of the safe constants.
     *
     * @param object $call The call (a PHP-Parser function call node).
     * @param int $position The position of the type argument.
     * @return bool
     */
    private static function safe_type(object $call, int $position): bool {
        $type = $call->getArgs()[$position]->value ?? null;

        return $type !== null && $type->getType() === 'Expr_ConstFetch'
            && in_array(strtoupper(ltrim($type->name->toString(), '\\')), self::SAFE, true);
    }
}
