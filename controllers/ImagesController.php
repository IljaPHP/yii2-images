<?php
/**
 * Created by PhpStorm.
 * User: costa
 * Date: 25.06.14
 * Time: 15:35
 */

namespace rico\yii2images\controllers;

use yii\web\Controller;
use yii;
use \rico\yii2images\ModuleTrait;

class ImagesController extends Controller
{
    use ModuleTrait;
    public function actionIndex()
    {
        echo "Hello, man. It's ok, dont worry.";
    }

    public function actionTestTest()
    {
        echo "Hello, man. It's ok, dont worry.";
    }


    /**
     *
     * All we need is love. No.
     * We need item (by id or another property) and alias (or images number)
     * @param $item
     * @param $dirtyAlias
     *
     */
    public function actionImageByItemAndAlias($item, $dirtyAlias)
    {
        $mimeTypes = [
            'webp' => 'image/webp',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
        ];
        $extension = strtolower(pathinfo($dirtyAlias, PATHINFO_EXTENSION));
        if (!isset($mimeTypes[$extension])) {
            throw new \yii\web\HttpException(404, 'Unsupported image format');
        }

        $stem = pathinfo($dirtyAlias, PATHINFO_FILENAME);
        $image = $this->getModule()->resolveImage($item, $stem, $size);

        if ($image === null) {
            throw new \yii\web\HttpException(404, 'There is no images');
        }

        return Yii::$app->getResponse()->sendFile($image->getPathForFormat($size, $extension), null, [
            'mimeType' => $mimeTypes[$extension],
            'inline' => true,
        ]);
    }
}
