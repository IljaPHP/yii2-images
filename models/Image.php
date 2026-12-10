<?php


/**
 * This is the model class for table "image".
 *
 * @property integer $id
 * @property string $filePath
 * @property integer $itemId
 * @property integer $isMain
 * @property string $modelName
 * @property string $urlAlias
 */

namespace rico\yii2images\models;

use Yii;
use yii\base\Exception;
use yii\helpers\Url;
use yii\helpers\BaseFileHelper;
use \rico\yii2images\ModuleTrait;


class Image extends \yii\db\ActiveRecord
{
    use ModuleTrait;


    private $helper = false;


    public function clearCache()
    {
        $subDir = $this->getSubDur();

        $dirToRemove = $this->getModule()->getCachePath() . DIRECTORY_SEPARATOR . $subDir;

        if (preg_match('/' . preg_quote($this->modelName, '/') . '/', $dirToRemove)) {
            BaseFileHelper::removeDirectory($dirToRemove);

        }

        return true;
    }

    public function getExtension()
    {
        $ext = pathinfo($this->getPathToOrigin(), PATHINFO_EXTENSION);
        return $ext;
    }

    public function getPathToOrigin()
    {

        $base = $this->getModule()->getStorePath();

        $filePath = $base . DIRECTORY_SEPARATOR . $this->filePath;
        $filePathWebp = str_replace('.jpg', '.webp', $filePath);
        if (file_exists($filePathWebp))
            return $filePathWebp;
        return $filePath;
    }


    public function getSizes()
    {
        $info = @getimagesize($this->getPathToOrigin());
        if (!$info) {
            throw new \RuntimeException('Не удалось определить размер оригинала.');
        }
        return ['width' => $info[0], 'height' => $info[1]];
    }

    public function getSizesWhen($sizeString)
    {

        $size = $this->getModule()->parseSize($sizeString);
        if (!$size) {
            throw new \Exception('Bad size..');
        }


        $sizes = $this->getSizes();

        $imageWidth = $sizes['width'];
        $imageHeight = $sizes['height'];
        $newSizes = [];
        if (!$size['width']) {
            $newWidth = $imageWidth * ($size['height'] / $imageHeight);
            $newSizes['width'] = intval($newWidth);
            $newSizes['height'] = $size['height'];
        } elseif (!$size['height']) {
            $newHeight = intval($imageHeight * ($size['width'] / $imageWidth));
            $newSizes['width'] = $size['width'];
            $newSizes['height'] = $newHeight;
        }

        return $newSizes;
    }

    public function getUrl($size = false)
    {
        return \yii\helpers\Url::toRoute([
            '/' . $this->getModule()->id . '/images/image-by-item-and-alias',
            'item' => $this->modelName . $this->itemId,
            'dirtyAlias' => $this->urlAlias . ($size ? '_' . $size : '') . '.webp',
        ]);
    }

    public function getPath($size = false)
    {
        return $this->getPathForFormat($size, $this->requestedExtension());
    }

    /** Формат запроса передаётся явно: URL .webp никогда не читает fallback .jpg. */
    public function getPathForFormat($size, string $extension): string
    {
        $path = $this->versionPath($size, $extension);
        if (!$this->hasExpectedFormat($path, $extension)) {
            $this->generateVersion($this->getPathToOrigin(), $size, $extension);
        }
        if (!is_file($path)) {
            throw new \RuntimeException('Не удалось создать миниатюру.');
        }
        return $path;
    }

    public function createVersion($imagePath, $sizeString = false)
    {
        return $this->generateVersion($imagePath, $sizeString, 'webp');
    }

    /** Формат нужен также старому контроллеру, передающему только размер. */
    private function requestedExtension(): string
    {
        $controller = Yii::$app->controller;
        $alias = $controller->actionParams['dirtyAlias'] ?? null;
        $request = Yii::$app->get('request', false);
        if ($alias === null && $request instanceof \yii\web\Request) {
            $alias = $request->getQueryParam('dirtyAlias');
        }
        if (is_string($alias) && preg_match('/\.(webp|jpg|jpeg|png|gif)$/iD', $alias, $match)) {
            return strtolower($match[1]);
        }
        return 'webp';
    }

    public function getContent($size = false)
    {
        $content = file_get_contents($this->getPath($size));
        if ($content === false) {
            throw new \RuntimeException('Не удалось прочитать сгенерированную миниатюру.');
        }
        return $content;
    }

    private function versionPath($size, string $extension): string
    {
        if (!preg_match('/^[a-zA-Z0-9_-]+$/D', (string)$this->urlAlias)) {
            throw new \RuntimeException('Некорректный alias изображения.');
        }
        if ($size !== null && $size !== false && $size !== ''
            && !preg_match('/^(?:[1-9][0-9]*x(?:[1-9][0-9]*)?|x[1-9][0-9]*)$/D', (string)$size)) {
            throw new \RuntimeException('Некорректный размер миниатюры.');
        }
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            throw new \RuntimeException('Неподдерживаемый формат миниатюры.');
        }
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9]*$/D', (string)$this->modelName)
            || filter_var($this->itemId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new \RuntimeException('Некорректный владелец изображения.');
        }
        return rtrim($this->getModule()->getCachePath(), '/\\') . '/' . $this->getSubDur()
            . '/' . $this->urlAlias . ($size ? '_' . $size : '') . '.' . $extension;
    }

    private function hasExpectedFormat(string $path, string $extension): bool
    {
        $info = is_file($path) ? @getimagesize($path) : false;
        $expected = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
            'webp' => 'image/webp', 'gif' => 'image/gif'][$extension];
        return $info !== false && $info['mime'] === $expected;
    }

    private function generateVersion(string $source, $size, string $extension)
    {
        $destination = $this->versionPath($size, $extension);
        BaseFileHelper::createDirectory(dirname($destination));
        $lock = ImageThumbnailGuard::lock($destination);
        $slot = null;
        $temporary = null;
        try {
            clearstatcache(true, $destination);
            if ($this->hasExpectedFormat($destination, $extension)) {
                return null;
            }
            $slot = ImageThumbnailGuard::generationSlot();
            $temporary = dirname($destination) . '/generating-' . bin2hex(random_bytes(12)) . '.' . $extension;
            if ($this->getModule()->graphicsLibrary === 'Imagick') {
                $this->renderImagick($source, $temporary, $size, $extension);
            } else {
                $this->renderGd($source, $temporary, $size, $extension);
            }
            $check = ImageThumbnailGuard::decode($temporary);
            imagedestroy($check);
            $expected = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
                'webp' => 'image/webp', 'gif' => 'image/gif'][$extension];
            if (getimagesize($temporary)['mime'] !== $expected) {
                throw new \RuntimeException('Содержимое не соответствует расширению миниатюры.');
            }
            if (!rename($temporary, $destination)) {
                throw new \RuntimeException('Не удалось опубликовать миниатюру.');
            }
            return null;
        } catch (\Throwable $e) {
            Yii::error(['file' => $destination, 'origin' => $source, 'error' => $e->getMessage()], 'thumbnailGeneration');
            throw $e;
        } finally {
            if ($temporary !== null && is_file($temporary)) {
                @unlink($temporary);
            }
            ImageThumbnailGuard::unlock($slot);
            ImageThumbnailGuard::unlock($lock);
        }
    }

    private function renderGd(string $sourcePath, string $destination, $sizeString, string $extension): void
    {
        $info = @getimagesize($sourcePath);
        if (!$info) {
            throw new \RuntimeException('Не найден читаемый оригинал: ' . $sourcePath);
        }
        $sourceWidth = (int)$info[0];
        $sourceHeight = (int)$info[1];
        $width = $sourceWidth;
        $height = $sourceHeight;
        $cropWidth = $sourceWidth;
        $cropHeight = $sourceHeight;
        $sourceX = 0;
        $sourceY = 0;
        if ($sizeString) {
            $size = $this->getModule()->parseSize($sizeString);
            $width = (int)$size['width'];
            $height = (int)$size['height'];
            if ($width && $height) {
                $scale = max($width / $sourceWidth, $height / $sourceHeight);
                $cropWidth = max(1, (int)round($width / $scale));
                $cropHeight = max(1, (int)round($height / $scale));
                $sourceX = (int)floor(($sourceWidth - $cropWidth) / 2);
                $sourceY = (int)floor(($sourceHeight - $cropHeight) / 2);
            } elseif ($width) {
                $height = max(1, (int)round($sourceHeight * $width / $sourceWidth));
            } else {
                $width = max(1, (int)round($sourceWidth * $height / $sourceHeight));
            }
        }
        ImageThumbnailGuard::assertMemory($sourceWidth, $sourceHeight, $width * $height);
        $source = ImageThumbnailGuard::decode($sourcePath);
        $target = null;
        try {
            $target = imagecreatetruecolor($width, $height);
            if (!$target) {
                throw new \RuntimeException('Не удалось выделить память для миниатюры.');
            }
            if (in_array($extension, ['jpg', 'jpeg'], true)) {
                imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
                imagealphablending($target, true);
            } else {
                imagealphablending($target, false);
                imagesavealpha($target, true);
                imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));
            }
            if (!imagecopyresampled($target, $source, 0, 0, $sourceX, $sourceY,
                $width, $height, $cropWidth, $cropHeight)) {
                throw new \RuntimeException('Ошибка масштабирования изображения.');
            }
            if ($this->getModule()->waterMark) {
                $this->watermarkGd($target);
            }
            switch ($extension) {
                case 'jpg':
                case 'jpeg': $saved = imagejpeg($target, $destination, 90); break;
                case 'png': $saved = imagepng($target, $destination, 6); break;
                case 'gif': $saved = imagegif($target, $destination); break;
                case 'webp': $saved = imagewebp($target, $destination, 90); break;
                default: $saved = false;
            }
            if (!$saved) {
                throw new \RuntimeException('Ошибка кодирования миниатюры.');
            }
        } finally {
            if ($target) {
                imagedestroy($target);
            }
            imagedestroy($source);
        }
    }
    private function watermarkGd($target): void
    {
        $source = ImageThumbnailGuard::decode(Yii::getAlias($this->getModule()->waterMark));
        $mark = null;
        try {
            $factor = min(1, imagesx($target) * 0.4 / imagesx($source), imagesy($target) * 0.4 / imagesy($source));
            $width = max(1, (int)floor(imagesx($source) * $factor));
            $height = max(1, (int)floor(imagesy($source) * $factor));
            $mark = imagecreatetruecolor($width, $height);
            imagealphablending($mark, false);
            imagesavealpha($mark, true);
            imagecopyresampled($mark, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));
            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    $color = imagecolorat($mark, $x, $y);
                    $alpha = 127 - (int)round((127 - (($color >> 24) & 127)) * 0.5);
                    imagesetpixel($mark, $x, $y, imagecolorallocatealpha($mark,
                        ($color >> 16) & 255, ($color >> 8) & 255, $color & 255, $alpha));
                }
            }
            imagealphablending($target, true);
            imagecopy($target, $mark, max(0, imagesx($target) - $width - 10),
                max(0, imagesy($target) - $height - 10), 0, 0, $width, $height);
        } finally {
            if ($mark) {
                imagedestroy($mark);
            }
            imagedestroy($source);
        }
    }

    private function renderImagick(string $source, string $destination, $sizeString, string $extension): void
    {
        $info = @getimagesize($source);
        if (!$info) {
            throw new \RuntimeException('Нечитаемый оригинал.');
        }
        $size = $sizeString ? $this->getModule()->parseSize($sizeString) : null;
        $targetPixels = 0;
        if ($size) {
            $w = (int)$size['width'];
            $h = (int)$size['height'];
            $targetPixels = $w && $h ? $w * $h
                : ($w ? $w * max(1, (int)round($info[1] * $w / $info[0]))
                    : $h * max(1, (int)round($info[0] * $h / $info[1])));
        }
        ImageThumbnailGuard::assertMemory((int)$info[0], (int)$info[1], $targetPixels);
        $image = new \Imagick($source);
        try {
            $image->setIteratorIndex(0);
            if ($size) {
                if ($size['width'] && $size['height']) {
                    $image->cropThumbnailImage($size['width'], $size['height']);
                } else {
                    $image->thumbnailImage((int)$size['width'], (int)$size['height']);
                }
            }
            if ($this->getModule()->waterMark) {
                $mark = new \Imagick(Yii::getAlias($this->getModule()->waterMark));
                try {
                    $mark->thumbnailImage(max(1, (int)($image->getImageWidth() * 0.4)),
                        max(1, (int)($image->getImageHeight() * 0.4)), true);
                    $mark->setImageAlphaChannel(\Imagick::ALPHACHANNEL_ACTIVATE);
                    $mark->evaluateImage(\Imagick::EVALUATE_MULTIPLY, 0.5, \Imagick::CHANNEL_ALPHA);
                    $image->compositeImage($mark, \Imagick::COMPOSITE_OVER,
                        max(0, $image->getImageWidth() - $mark->getImageWidth() - 10),
                        max(0, $image->getImageHeight() - $mark->getImageHeight() - 10));
                } finally {
                    $mark->clear();
                }
            }
            $image->setImageFormat($extension === 'jpg' ? 'jpeg' : $extension);
            $image->setImageCompressionQuality(90);
            if (!$image->writeImage($destination)) {
                throw new \RuntimeException('Ошибка записи Imagick.');
            }
        } finally {
            $image->clear();
        }
    }


    public function setMain($isMain = true)
    {
        if ($isMain) {
            $this->isMain = 1;
        } else {
            $this->isMain = 0;
        }

    }

    protected function getSubDur()
    {
        return \yii\helpers\Inflector::pluralize($this->modelName) . '/' . $this->modelName . $this->itemId;
    }


    /**
     * @inheritdoc
     */
    public static function tableName()
    {
        return '{{%image}}';
    }

    /**
     * @inheritdoc
     */
    public function rules()
    {
        return [
            [['filePath', 'itemId', 'modelName', 'urlAlias'], 'required'],
            [['itemId', 'isMain'], 'integer'],
            [['name'], 'string', 'max' => 80],
            [['filePath', 'urlAlias'], 'string', 'max' => 400],
            [['modelName'], 'string', 'max' => 150]
        ];
    }

    /**
     * @inheritdoc
     */
    public function attributeLabels()
    {
        return [
            'id' => 'ID',
            'filePath' => 'File Path',
            'itemId' => 'Item ID',
            'isMain' => 'Is Main',
            'modelName' => 'Model Name',
            'urlAlias' => 'Url Alias',
        ];
    }
}


/** Служебный класс: отдельные файлы и изменения vendor-зависимостей не нужны. */
class ImageThumbnailGuard
{
    /** Строгое декодирование: JPEG с предупреждением о повреждении не принимаем. */
    public static function decode(string $path)
    {
        $info = @getimagesize($path);
        if (!$info) {
            throw new \RuntimeException('Файл не распознан как изображение: ' . $path);
        }
        self::assertMemory((int)$info[0], (int)$info[1]);
        $loaders = [
            'image/jpeg' => 'imagecreatefromjpeg', 'image/png' => 'imagecreatefrompng',
            'image/webp' => 'imagecreatefromwebp', 'image/gif' => 'imagecreatefromgif',
        ];
        $loader = $loaders[$info['mime']] ?? null;
        if (!$loader || !function_exists($loader)) {
            throw new \RuntimeException('Недоступен декодер ' . $info['mime']);
        }
        $warning = null;
        set_error_handler(static function ($severity, $message) use (&$warning) {
            $warning = $message;
            return true;
        });
        try {
            $image = $loader($path);
        } finally {
            restore_error_handler();
        }
        if (!$image || $warning !== null) {
            if ($image) {
                imagedestroy($image);
            }
            throw new \UnexpectedValueException('Ошибка декодирования: ' . ($warning ?? $path));
        }
        return $image;
    }

    public static function assertMemory(int $width, int $height, int $targetPixels = 0): void
    {
        if ($width <= 0 || $height <= 0 || $width * $height > 25000000 || $targetPixels > 25000000) {
            throw new \RuntimeException('Изображение превышает лимит проверки/генерации 25 Мп.');
        }
        $limit = trim(ini_get('memory_limit'));
        if ($limit === '-1' || $limit === '') {
            return;
        }
        $bytes = (float)$limit;
        $unit = strtolower(substr($limit, -1));
        $bytes *= ['g' => 1073741824, 'm' => 1048576, 'k' => 1024][$unit] ?? 1;
        $need = ($width * $height + $targetPixels) * 8 + 16 * 1048576;
        if (memory_get_usage(true) + $need > $bytes) {
            throw new \RuntimeException('Недостаточно memory_limit для безопасной обработки изображения.');
        }
    }

    /** Блокировка стабильного пути; lock-файлы не удаляются во избежание гонки inode. */
    public static function lock(string $key, float $timeout = 30)
    {
        $dir = Yii::getAlias('@root/runtime/thumbnail-locks');
        BaseFileHelper::createDirectory($dir);
        $handle = fopen($dir . '/' . hash('sha256', $key) . '.lock', 'c');
        if (!$handle) {
            throw new \RuntimeException('Не удалось открыть блокировку миниатюры.');
        }
        $deadline = microtime(true) + $timeout;
        do {
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                return $handle;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);
        fclose($handle);
        throw new \RuntimeException('Истекло ожидание генерации миниатюры.');
    }

    /** Не больше двух генераций одновременно на одном сервере/общей файловой системе. */
    public static function generationSlot()
    {
        $dir = Yii::getAlias('@root/runtime/thumbnail-locks');
        BaseFileHelper::createDirectory($dir);
        $handles = [];
        try {
            for ($i = 0; $i < 2; $i++) {
                $handle = fopen($dir . '/generation-' . $i . '.lock', 'c');
                if (!$handle) {
                    throw new \RuntimeException('Не удалось открыть слот генерации.');
                }
                $handles[] = $handle;
            }
            $deadline = microtime(true) + 30;
            do {
                foreach ($handles as $index => $handle) {
                    if (flock($handle, LOCK_EX | LOCK_NB)) {
                        unset($handles[$index]);
                        return $handle;
                    }
                }
                usleep(50000);
            } while (microtime(true) < $deadline);
            throw new \RuntimeException('Заняты оба слота генерации миниатюр.');
        } finally {
            foreach ($handles as $handle) {
                fclose($handle);
            }
        }
    }

    public static function unlock($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}