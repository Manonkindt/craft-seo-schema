<?php

namespace manonkindt\seoschema\controllers;

use Craft;
use craft\web\Controller;
use manonkindt\seoschema\models\SiteDefaults;
use manonkindt\seoschema\Plugin;
use yii\web\Response;

class DefaultsController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Plugin::PERMISSION_DEFAULTS);
        return true;
    }

    public function actionIndex(?SiteDefaults $defaults = null): Response
    {
        $site = \craft\helpers\Cp::requestedSite() ?? Craft::$app->getSites()->getPrimarySite();
        $defaults ??= Plugin::getInstance()->defaults->getForSite($site->id);

        return $this->renderTemplate('seo-schema/_defaults/index.twig', [
            'defaults' => $defaults,
            'site' => $site,
            'image' => $defaults->getImage(),
            'orgLogo' => $defaults->getOrgLogo(),
            'orgTypes' => \manonkindt\seoschema\schema\Catalog::organizationTypes(),
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $request = Craft::$app->getRequest();

        $siteId = (int)$request->getRequiredBodyParam('siteId');
        $site = Craft::$app->getSites()->getSiteById($siteId);
        if (!$site || !Craft::$app->getUser()->checkPermission('editSite:' . $site->uid)) {
            throw new \yii\web\ForbiddenHttpException('User not permitted to edit this site.');
        }

        $imageId = $request->getBodyParam('imageId');
        if (is_array($imageId)) {
            $imageId = reset($imageId);
        }

        $defaults = new SiteDefaults([
            'siteId' => $siteId,
            'siteName' => $request->getBodyParam('siteName') ?: null,
            'titleTemplate' => trim((string)$request->getBodyParam('titleTemplate')),
            'homepageTitle' => $request->getBodyParam('homepageTitle') ?: null,
            'description' => $request->getBodyParam('description') ?: null,
            'imageId' => $imageId ? (int)$imageId : null,
            'twitterHandle' => $request->getBodyParam('twitterHandle') ?: null,
        ]);
        foreach (array_keys(SiteDefaults::VERIFICATION) as $attr) {
            $defaults->$attr = SiteDefaults::verificationCode($request->getBodyParam($attr));
        }
        foreach (SiteDefaults::ORG_FIELDS as $attr) {
            $value = $request->getBodyParam($attr);
            if (is_array($value)) {
                $value = reset($value);
            }
            $value = is_string($value) ? trim($value) : $value;
            $defaults->$attr = $value === '' || $value === null || $value === false ? null : ($attr === 'orgLogoId' ? (int)$value : $value);
        }
        if ($defaults->orgCountry) {
            $defaults->orgCountry = strtoupper($defaults->orgCountry);
        }

        if (!Plugin::getInstance()->defaults->save($defaults)) {
            return $this->asModelFailure($defaults, Craft::t('seo-schema', 'Couldn’t save the SEO defaults.'), 'defaults');
        }

        return $this->asModelSuccess($defaults, Craft::t('seo-schema', 'SEO defaults saved.'));
    }
}
