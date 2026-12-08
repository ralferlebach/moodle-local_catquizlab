<?php
// Psalm plugin for local_catquizlab (#190 AK01), loaded by psalm.xml in every run: an (object) cast of an array is a
// stdClass. PHP always makes it one; Psalm 5 types it as a shaped object that it does not accept where stdClass is
// declared, which Moodle's APIs and this plugin do throughout ($DB->update_record((object) [...]), a function
// returning \stdClass). The taint the value carries is kept.

namespace LocalCatquizlab\StaticAnalysis;

use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\Type;

/**
 * The rule; Psalm registers the hooks of each class in a plugin file. The syntax tree is read through the nodes'
 * getType() names: the Psalm PHAR carries PHP-Parser under a prefixed namespace.
 */
final class ObjectCastPlugin implements AfterExpressionAnalysisInterface {
    public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool {
        $expr = $event->getExpr();
        if ($expr->getType() !== 'Expr_Cast_Object') {
            return null;
        }
        $types = $event->getStatementsSource()->getNodeTypeProvider();
        $inner = $types->getType($expr->expr);
        if ($inner === null || !$inner->isArray()) {
            return null;
        }
        $old = $types->getType($expr);
        $type = Type::parseString('stdClass');
        if ($old !== null && $old->parent_nodes !== []) {
            $type = $type->setParentNodes($old->parent_nodes);
        }
        $types->setType($expr, $type);

        return null;
    }
}
