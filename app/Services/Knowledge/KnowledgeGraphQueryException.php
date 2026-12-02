<?php

namespace App\Services\Knowledge;

use RuntimeException;

/**
 * 「グラフに質問する」で AI に聞く前に止めたとき（graph.json がない・質問に合うノードがない）。メッセージはそのまま利用者に見せる。
 */
class KnowledgeGraphQueryException extends RuntimeException {}
