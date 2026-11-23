import { formatBytes, shrinkImage } from './image-compress';
import { cleanPastedHtml } from './rich-paste';

// Blade の Alpine から使う（制作の素材のアップロード）。
window.shrinkImage = shrinkImage;
window.formatBytes = formatBytes;

// Blade の Alpine から使う（情報源の詳細の「本文を貼り付ける」）。
window.cleanPastedHtml = cleanPastedHtml;
