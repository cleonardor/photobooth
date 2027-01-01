<?php
require_once __DIR__ . '/../admin_boot.php';

use Photobooth\Collage;
use Photobooth\Exception\CustomCollageException;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\CustomCollageService;
use Photobooth\Service\ApplicationService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\AdminInput;
use Photobooth\Utility\FontUtility;
use Photobooth\Utility\ImageUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Service\AssetService;

$configurationService = ConfigurationService::getInstance();

$languageService = LanguageService::getInstance();
$pageTitle = 'Collage generator - ' . ApplicationService::getInstance()->getTitle();

$customCollageService = new CustomCollageService(
    PathUtility::getAbsolutePath('private/collage/layouts'),
    PathUtility::getAbsolutePath('template/collage')
);
$legacyCollagePath = PathUtility::getAbsolutePath(Collage::EDITOR_LAYOUT_FILE);
$hasLegacyCollage = is_file($legacyCollagePath);
$errorMessage = '';
$infoMessage = '';

$collageJson = '';
$startPreloaded = false;
$loadedRef = '';
$collageName = '';
$collageOrientation = (string) $config['collage']['orientation'];
$collageDuplicate = false;

$translateCollageError = function (CustomCollageException $exception) use ($languageService): string {
    $context = $exception->getContext();
    $replacements = [];
    if (isset($context['name'])) {
        $replacements['%name%'] = htmlspecialchars((string) $context['name'], ENT_QUOTES);
    }
    if (isset($context['orientation'])) {
        $replacements['%orientation%'] = $languageService->translate('collage:generator:orientation_' . $context['orientation']);
    }

    return strtr($languageService->translate($exception->getTranslationKey()), $replacements);
};

$parseRef = function (string $ref): array {
    $parts = explode('/', $ref, 2);
    if (count($parts) !== 2) {
        throw new CustomCollageException('collage:generator:error_invalid_request');
    }

    return ['orientation' => $parts[0], 'id' => $parts[1]];
};

$saveAdminConfig = function (array $newConfig) use ($configurationService, &$config): void {
    if ($newConfig !== $config) {
        $configurationService->update($newConfig);
        $config = $newConfig;
    }
};

$demoImages = ImageUtility::getDemoImages(8);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = (string) $_POST['action'];
    $originalRef = (string) ($_POST['original-ref'] ?? '');
    try {
        if ($action === 'delete') {
            $ref = $parseRef($originalRef);
            if (CustomCollageService::isActive($config['collage'], $ref['orientation'], $ref['id'])) {
                throw new CustomCollageException('collage:generator:error_delete_active');
            }
            $customCollageService->delete($ref['orientation'], $ref['id']);
            $newConfig = $config;
            $newConfig['collage'] = CustomCollageService::removeFromConfig($newConfig['collage'], $ref['id'], $customCollageService->existsInAnyOrientation($ref['id']));
            $saveAdminConfig($newConfig);
            header('Location: ' . $_SERVER['PHP_SELF'] . '?deleted=1', true, 303);
            exit();
        }

        if ($action !== 'save' && $action !== 'save_as') {
            throw new CustomCollageException('collage:generator:error_invalid_request');
        }

        // Keep what the user sent so the form is not lost on error
        $collageName = (string) ($_POST['collage-name'] ?? '');
        $collageOrientation = (string) ($_POST['collage-orientation'] ?? '');
        $collageDuplicate = ($_POST['collage-duplicate'] ?? '0') === '1';
        $posted = json_decode((string) ($_POST['new-configuration'] ?? ''), true);
        if (is_array($posted)) {
            $collageJson = $posted;
            $startPreloaded = true;
        }

        $original = null;
        if ($action === 'save') {
            if ($originalRef === '' || $originalRef === 'legacy') {
                throw new CustomCollageException('collage:generator:error_invalid_request');
            }
            $original = $parseRef($originalRef);
            $loadedRef = $originalRef;
            // Moving the active collage to the other orientation would leave Admin pointing at a missing file
            if ($collageOrientation !== $original['orientation'] && CustomCollageService::isActive($config['collage'], $original['orientation'], $original['id'])) {
                throw new CustomCollageException('collage:generator:error_move_active');
            }
        }
        if (!is_array($posted)) {
            throw new CustomCollageException('collage:generator:error_invalid_request');
        }

        $saved = $customCollageService->save(
            $posted,
            $collageName,
            $collageOrientation,
            $collageDuplicate,
            $original['orientation'] ?? null,
            $original['id'] ?? null
        );

        $newConfig = $config;
        if ($original !== null && $original['id'] !== $saved['id']) {
            $newConfig['collage'] = CustomCollageService::renameInConfig(
                $newConfig['collage'],
                $original['orientation'],
                $original['id'],
                $saved['id'],
                $customCollageService->existsInAnyOrientation($original['id'])
            );
        }
        if ($newConfig['collage']['enabled'] && CustomCollageService::isActive($newConfig['collage'], $saved['orientation'], $saved['id'])) {
            $limitData = Collage::calculateLimit($newConfig['collage']);
            $newConfig['collage']['limit'] = $limitData['limit'];
            $newConfig['collage']['placeholder'] = $limitData['placeholderEnabled'];
            if ($newConfig['collage']['limit'] < 1) {
                $newConfig['collage']['enabled'] = false;
            }
        }
        $saveAdminConfig($newConfig);

        header('Location: ' . $_SERVER['PHP_SELF'] . '?layout=' . rawurlencode($saved['orientation'] . '/' . $saved['id']) . '&saved=1', true, 303);
        exit();
    } catch (CustomCollageException $exception) {
        $errorMessage = $translateCollageError($exception);
    } catch (\Exception $exception) {
        $errorMessage = $languageService->translate('collage:generator:configuration_saving_error');
    }
} elseif (isset($_GET['layout']) && $_GET['layout'] !== '') {
    $requestedRef = (string) $_GET['layout'];
    try {
        if ($requestedRef === 'legacy') {
            $legacy = $hasLegacyCollage ? json_decode((string) file_get_contents($legacyCollagePath), true) : null;
            if (!is_array($legacy)) {
                throw new CustomCollageException('collage:generator:error_not_found');
            }
            $collageJson = $legacy;
            $collageName = isset($legacy['name']) && is_string($legacy['name']) ? $legacy['name'] : '';
        } else {
            $ref = $parseRef($requestedRef);
            $collageJson = $customCollageService->load($ref['orientation'], $ref['id']);
            $collageName = isset($collageJson['name']) && is_string($collageJson['name']) ? $collageJson['name'] : $ref['id'];
            $collageOrientation = $ref['orientation'];
            $collageDuplicate = str_starts_with($ref['id'], '2x');
        }
        $loadedRef = $requestedRef;
        $startPreloaded = true;
    } catch (CustomCollageException $exception) {
        $errorMessage = $translateCollageError($exception);
        $collageJson = '';
    }
}

if (isset($_GET['saved'])) {
    $infoMessage = $languageService->translate('collage:generator:configuration_saved');
} elseif (isset($_GET['deleted'])) {
    $infoMessage = $languageService->translate('collage:generator:collage_deleted');
}

$savedCollages = $customCollageService->list();
$canSaveInPlace = $loadedRef !== '' && $loadedRef !== 'legacy';

// What the editor has open, shown under the list so it is always clear what Save writes to
$editingName = $languageService->translate('collage:generator:new_collage');
if ($loadedRef === 'legacy') {
    $editingName = $languageService->translate('collage:generator:legacy');
} elseif ($loadedRef !== '') {
    $editingName = $collageName;
    foreach ($savedCollages as $entry) {
        if ($entry['orientation'] . '/' . $entry['id'] === $loadedRef) {
            $editingName = $entry['name'];
            break;
        }
    }
}

include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');

$font_paths = [
    PathUtility::getAbsolutePath('resources/fonts'),
    PathUtility::getAbsolutePath('private/fonts')
];

$font_family_options = [];

$font_styles = '<style>';
foreach ($font_paths as $path) {
    try {
        $files = FontUtility::getFontsFromPath($path, false);
        $files = array_map(fn ($file): string => PathUtility::getPublicPath($file), $files);
        if (count($files) > 0) {
            foreach ($files as $name => $path) {
                $font_styles .= '
					@font-face {
						font-family: "' . $name . '";
						src: url(' . $path . ') format("truetype");
					}
				';
                $font_family_options[$path] = $name;
            }
        }
    } catch (\Exception $e) {
        $font_styles .= '';
    }
}
$font_styles .= '</style>';

?>

<div class="w-full h-screen bg-brand-2 px-3 md:px-6 py-6 md:py-12 overflow-x-hidden overflow-y-auto">
	<?= $font_styles ?>
    <style>
        :root {
            --modal-backdrop: rgba(0, 0, 0, 0.8);
            --modal-color: #313131;
            --modal-background: #fff;
            --modal-font-size: inherit;
            --modal-line-height: inherit;
            --modal-padding: 2rem;
            --modal-spacing: 2rem;
            --modal-button-color: var(--button-font-color);
            --modal-button-background: var(--primary-color);
            --modal-button-font-size: 1rem;
            --modal-button-font-weight: 400;
            --modal-button-icon-size: 1rem;
            --modal-button-padding-y: 1rem;
            --modal-button-padding-x: 1rem;
            --modal-button-border-width: 0;
            --modal-button-border-color: var(--border-color);
            --modal-button-border-radius: 0;
            --modal-button-height: auto;
            --modal-button-width: auto;
            --modal-button-gap: 0.25rem;
            --modal-button-direction: row;
            --modal-button-focus-background: color-mix(in srgb, var(--modal-button-background), var(--modal-button-color) 20%);
        }
        .modal {
            display: flex;
            position: fixed;
            top: 0;
            right: 0;
            bottom: 0;
            left: 0;
            background: var(--modal-backdrop);
            justify-content: center;
            align-items: center;
            z-index: 16777372;
        }
        .modal-inner {
            flex-direction: column;
            display: flex;
            position: relative;
            color: var(--modal-color);
            background: var(--modal-background);
            max-width: calc(100dvw - var(--modal-spacing) * 2);
            max-height: calc(100dvh - var(--modal-spacing) * 2);
        }
        .modal-body {
            overflow-y: scroll;
            font-size: var(--modal-font-size);
            line-height: var(--modal-line-height);
            padding: var(--modal-padding);
        white-space: pre;
        }
        .modal-body img {
            display: block;
            margin: 0 auto;
            height: auto;
            max-width: 100%;
        }
        .modal-body > *:first-child {
            margin-top: 0;
        }
        .modal-body > *:last-child {
            margin-bottom: 0;
        }
        .modal-buttonbar {
            display: flex;
            background: color-mix(in srgb, var(--modal-button-background), var(--modal-button-color) 40%);
            gap: 1px;
        }
        .modal-button {
            flex-grow: 1;
            display: inline-flex;
            flex-direction: var(--modal-button-direction);
            padding: var(--modal-button-padding-y) var(--modal-button-padding-x);
            gap: var(--modal-button-gap);
            font-size: var(--modal-button-font-size);
            font-weight: var(--modal-button-font-weight);
            color: var(--modal-button-color);
            text-align: center;
            text-decoration: none;
            vertical-align: middle;
            cursor: pointer;
            user-select: none;
            height: var(--modal-button-height);
            width: var(--modal-button-width);
            border: var(--modal-button-border-width) solid var(--modal-button-border-color);
            border-radius: var(--modal-button-border-radius);
            background: var(--modal-button-background);
            justify-content: center;
            align-items: center;
            white-space: nowrap;
            line-height: 1;
        }
        .modal-button.focused, .modal-button:hover, .modal-button:focus {
            --modal-button-background: var(--modal-button-focus-background);
        }
        .modal-button[disabled] {
            opacity: 0.5;
        }
        .modal-button--icon {
            font-size: var(--modal-button-icon-size);
            display: flex;
            align-items: center;
            justify-content: center;
        }
    </style>
    <style id="fontselectedStyle"></style>
    <div class="w-full flex items-center justify-center flex-col">
        <div class="w-full max-w-[1500px] rounded-lg p-4 md:p-8 bg-white flex flex-col shadow-xl place-items-center relative">
            <div class="w-full text-center flex flex-col items-center justify-center text-2xl font-bold text-brand-1 mb-2">
                Collage Layout Generator
            </div>
            <div class="result_section mt-4 w-full flex gap-4 flex-col md:flex-row">
                <div class="result_positions md:max-h-[75vh] p-2 md:p-4 overflow-y-auto overflow-x-hidden flex-1">
                    <div class="general_settings">
                        <input id="current_config" type="hidden" value="<?= htmlspecialchars((string) json_encode($collageJson), ENT_QUOTES) ?>" />
                        <input id="start_preloaded" type="hidden" value="<?= $startPreloaded ? '1' : '' ?>" />
                        <input id="loaded_ref" type="hidden" value="<?= htmlspecialchars($loadedRef, ENT_QUOTES) ?>" />
                        <div class="w-full flex flex-col gap-4 mb-4 md:mb-8">
                            <div>
                                <span class="w-full flex flex-col text-xl font-bold text-brand-1 mb-2">
                                    <?= $languageService->translate('collage:generator:saved_collages') ?>
                                </span>
                                <select id="collage_list" class="w-full h-10 border-2 border-solid border-gray-300 focus:border-brand-1 rounded-md px-2">
                                    <option value=""<?= $loadedRef === '' ? ' selected="selected"' : '' ?>><?= htmlspecialchars($languageService->translate('collage:generator:new_collage'), ENT_QUOTES) ?></option>
                                    <?php foreach (CustomCollageService::ORIENTATIONS as $listOrientation) {
                                        $entries = array_filter($savedCollages, fn (array $entry): bool => $entry['orientation'] === $listOrientation);
                                        if (count($entries) === 0) {
                                            continue;
                                        } ?>
                                        <optgroup label="<?= htmlspecialchars($languageService->translate('collage:generator:orientation_' . $listOrientation), ENT_QUOTES) ?>">
                                            <?php foreach ($entries as $entry) {
                                                $entryRef = $entry['orientation'] . '/' . $entry['id']; ?>
                                                <option value="<?= htmlspecialchars($entryRef, ENT_QUOTES) ?>"<?= $entryRef === $loadedRef ? ' selected="selected"' : '' ?>><?= htmlspecialchars($entry['name'], ENT_QUOTES) ?></option>
                                            <?php } ?>
                                        </optgroup>
                                    <?php } ?>
                                    <?php if ($hasLegacyCollage) { ?>
                                        <option value="legacy"<?= $loadedRef === 'legacy' ? ' selected="selected"' : '' ?>><?= htmlspecialchars($languageService->translate('collage:generator:legacy'), ENT_QUOTES) ?></option>
                                    <?php } ?>
                                </select>
                                <div id="collage_editing" class="text-sm text-gray-600 mt-1">
                                    <?= htmlspecialchars(strtr($languageService->translate('collage:generator:editing'), ['%name%' => $editingName]), ENT_QUOTES) ?>
                                </div>
                            </div>
                            <div class="grid gap-2 grid-cols-2">
                                <?= AdminInput::renderCta('collage:generator:new', 'newCollage') ?>
                                <?= AdminInput::renderCta('collage:generator:delete', 'deleteCollage') ?>
                            </div>
                            <div class="grid gap-2 grid-cols-[repeat(auto-fit,_minmax(150px,_1fr))]">
                                <div class="col-span-2 flex flex-col">
                                    <?= AdminInput::renderInput(
                                        [
                                            'type' => 'text',
                                            'name' => 'collage_name',
                                            'value' => htmlspecialchars($collageName, ENT_QUOTES),
                                            'placeholder' => htmlspecialchars($languageService->translate('collage:generator:name'), ENT_QUOTES),
                                        ],
                                        'collage:generator:name'
                                    ) ?>
                                    <div id="collage_name_error" class="hidden text-sm text-red-600 mt-1">
                                        <?= htmlspecialchars($languageService->translate('collage:generator:error_name_2x'), ENT_QUOTES) ?>
                                    </div>
                                </div>
                                <div class="flex flex-col">
                                    <?= AdminInput::renderSelect(
                                        [
                                            'type' => 'select',
                                            'name' => 'collage_orientation',
                                            'value' => $collageOrientation,
                                            'options' => [
                                                'landscape' => $languageService->translate('collage:generator:orientation_landscape'),
                                                'portrait' => $languageService->translate('collage:generator:orientation_portrait'),
                                            ],
                                        ],
                                        'collage:generator:orientation'
                                    ) ?>
                                </div>
                                <div class="flex flex-col">
                                    <?= AdminInput::renderCheckbox(
                                        [
                                            'name' => 'collage_duplicate',
                                            'value' => $collageDuplicate ? 'true' : 'false',
                                        ],
                                        'collage:generator:duplicate'
                                    ) ?>
                                </div>
                            </div>
                            <div class="grid gap-2 grid-cols-2">
                                <?= AdminInput::renderCta('collage:generator:save', 'saveCollage') ?>
                                <?= AdminInput::renderCta('collage:generator:save_as_new', 'saveCollageAsNew') ?>
                            </div>
                        </div>
                        <div class="grid gap-2">
                        <div>
                            <span class="w-full flex flex-col text-xl font-bold text-brand-1 mb-2">
                                <?= $languageService->translate('general') ?>
                            </span>
                        </div>
                        <div class="grid gap-2 mb-4 grid-cols-[repeat(auto-fit,_minmax(150px,_1fr))]">
                            <div class="col-span-2 flex flex-col">
                                <?=
                                    AdminInput::renderColor(
                                        [
                                            'name' => 'background_color',
                                            'value' => '#FFFFFF',
                                            'placeholder' => 'background color',
                                            'attributes' => ['data-trigger' => 'general']
                                        ],
                                        'collage:collage_background_color'
                                    )
?>
                            </div>
                            <div class="col-span-2 flex flex-col">
                                <?= AdminInput::renderImageSelect(
                                    [
            'name' => 'generator-background',
            'value' => '',
            'paths' => [
                PathUtility::getAbsolutePath('resources/img/background'),
                PathUtility::getAbsolutePath('private/images/background'),
            ],
            'attributes' => ['data-trigger' => 'general']
        ],
                                    'collage:collage_background'
                                )
?>
                            </div>
                            <div class="col-span-2 flex flex-col">
                                <?=
    AdminInput::renderImageSelect(
        [
            'name' => 'generator-frame',
            'value' => '',
            'paths' => [
                PathUtility::getAbsolutePath('resources/img/frames'),
                PathUtility::getAbsolutePath('private/images/frames'),
            ],
            'attributes' => ['data-trigger' => 'general']
        ],
        'collage:collage_frame'
    )
?>
                            </div>
                            <div class="flex flex-col">
                                <?=
    AdminInput::renderInput(
        [
            'type' => 'number',
            'name' => 'final_width',
            'value' => '1500',
            'placeholder' => 'collage width',
            'attributes' => ['data-trigger' => 'general']
        ],
        'collage:generator:final_width'
    )
?>
                            </div>
                            <div class="flex flex-col">
                                <?=
    AdminInput::renderInput(
        [
            'type' => 'number',
            'name' => 'final_height',
            'value' => '1000',
            'placeholder' => 'collage height',
            'attributes' => ['data-trigger' => 'general']
        ],
        'collage:generator:final_height'
    )
?>
                            </div>
                            <div class="col-span-2 flex flex-col">
                                <?=
    AdminInput::renderSelect(
        [
            'type' => 'select',
            'name' => 'apply_frame',
            'options' => [
                'off' => 'Off',
                'always' => 'Always',
                'once' => 'Once',
            ],
            'value' => 'once',
            'attributes' => ['data-trigger' => 'general']
        ],
        'collage:collage_take_frame'
    )
?>
                            </div>
                            <div class="flex flex-col">
                                <?=
    AdminInput::renderCheckbox(
        [
            'name' => 'show-background',
            'value' => 'false',
            'attributes' => ['data-trigger' => 'general']
        ],
        'collage:generator:show_background'
    )
?>
                            </div>
                            <div class="flex flex-col">
                                <?=
    AdminInput::renderCheckbox(
        [
            'name' => 'show-frame',
            'value' => 'false',
            'attributes' => ['data-trigger' => 'general']
        ],
        'collage:generator:show_frame'
    )
?>
                            </div>
                        </div>
                        <div>
                            <span class="w-full flex flex-col text-xl font-bold text-brand-1 mb-2">
                                <?= $languageService->translate('collage:generator:placeholder_settings') ?>
                            </span>
                        </div>
                        <div class="grid gap-2 mb-4 grid-cols-[repeat(auto-fit,_minmax(150px,_1fr))]">
                            <div class="col-span-2 flex flex-col">
                                <?=
    AdminInput::renderCheckbox(
        [
            'name' => 'enable_placeholder_image',
            'value' => 'false',
            'attributes' => ['data-trigger' => 'general']
        ],
        'collage:collage_placeholder'
    )
?>
                            </div>
                            <div class="col-span-2 flex flex-col">
                                <?=
    AdminInput::renderInput(
        [
            'type' => 'number',
            'name' => 'placeholder_image_position',
            'value' => '1',
            'placeholder' => 'placehoder image position',
            'attributes' => [
                'min' => '1',
                'max' => '8',
                'data-trigger' => 'general'
            ]
        ],
        'collage:collage_placeholderposition'
    )
?>
                            </div>
                            <div class="col-span-2 flex flex-col">
                                <?=
    AdminInput::renderImageSelect(
        [
            'name' => 'placeholder_image',
            'value' => '',
            'paths' => [
                PathUtility::getAbsolutePath('resources/img/demo'),
                PathUtility::getAbsolutePath('private/images/placeholder'),
            ],
            'attributes' => ['data-trigger' => 'general']
        ],
        'choose_placeholder'
    )
?>
                            </div>
                        </div>
                        <div>
                            <span class="w-full flex flex-col text-xl font-bold text-brand-1 mb-2">
                                <?= $languageService->translate('text_settings') ?>
                            </span>
                        </div>
                        <div class="grid gap-2 mb-4 grid-cols-[repeat(auto-fit,_minmax(150px,_1fr))]">
                            <div class="col-span-2 flex flex-col">
                                <?=
    AdminInput::renderCheckbox(
        [
            'name' => 'text_enabled',
            'value' => 'false',
            'attributes' => ['data-trigger' => 'general']
        ],
        'collage:textoncollage_enabled'
    )
?>
                            </div>
                            <div class="col-span-2 flex flex-col">
                                <?=
    AdminInput::renderFontSelect(
        [
            'name' => 'text_font_family',
            'value' => '',
            'paths' => [
                PathUtility::getAbsolutePath('resources/fonts'),
                PathUtility::getAbsolutePath('private/fonts'),
            ],
            'attributes' => ['data-trigger' => 'general']
        ],
        'collage:textoncollage_font'
    )
?>
                            </div>
                            <div class="flex flex-col">
                            <?=
AdminInput::renderColor(
    [
        'name' => 'text_font_color',
        'value' => '#000000',
        'placeholder' => 'text font color',
        'attributes' => ['data-trigger' => 'general']
    ],
    'collage:textoncollage_font_color'
)
?>
                            </div>
                            <div class="flex flex-col">
                                <?=
        AdminInput::renderInput(
            [
                'type' => 'number',
                'name' => 'text_font_size',
                'value' => '50',
                'placeholder' => 'text font size',
                'attributes' => ['data-trigger' => 'general']
            ],
            'collage:textoncollage_font_size'
        )
?>
                            </div>
                            <div class="flex flex-col">
                                <?=
    AdminInput::renderInput(
        [
            'type' => 'text',
            'name' => 'text_line_1',
            'value' => 'Photobooth',
            'placeholder' => 'text line 1',
            'attributes' => ['data-trigger' => 'general']
        ],
        'collage:textoncollage_line1'
    )
?>
                            </div>
                            <div class="flex flex-col">
                                <?=
    AdminInput::renderInput(
        [
            'type' => 'text',
            'name' => 'text_line_2',
            'value' => 'we love',
            'placeholder' => 'text line 2',
            'attributes' => ['data-trigger' => 'general']
        ],
        'collage:textoncollage_line2'
    )
?>
                            </div>
                            <div class="flex flex-col">
                                <?=
    AdminInput::renderInput(
        [
            'type' => 'text',
            'name' => 'text_line_3',
            'value' => 'OpenSource',
            'placeholder' => 'text line 3',
            'attributes' => ['data-trigger' => 'general']
        ],
        'collage:textoncollage_line3'
    )
?>
                            </div>
                            <div class="flex flex-col">
                                <?=
    AdminInput::renderInput(
        [
            'type' => 'number',
            'name' => 'text_line_space',
            'value' => '90',
            'placeholder' => 'text line space',
            'attributes' => ['data-trigger' => 'general']
        ],
        'collage:textoncollage_linespace'
    )
?>
                            </div>
                            <div class="flex flex-col">
                                <?=
    AdminInput::renderInput(
        [
            'type' => 'number',
            'name' => 'text_location_x',
            'value' => '1470',
            'placeholder' => 'text location x',
            'attributes' => ['data-trigger' => 'general']
        ],
        'collage:textoncollage_locationx'
    )
?>
                            </div>
                            <div class="flex flex-col">
                                <?=
    AdminInput::renderInput(
        [
            'type' => 'number',
            'name' => 'text_location_y',
            'value' => '250',
            'placeholder' => 'text location y',
            'attributes' => ['data-trigger' => 'general']
        ],
        'collage:textoncollage_locationy'
    )
?>
                            </div>
                            <div class="col-span-2 flex flex-col">
                                <?=
    AdminInput::renderRange(
        [
            'type' => 'number',
            'name' => 'text_rotation',
            'value' => '0',
            'unit' => 'degrees',
            'range_min' => '-180',
            'range_max' => '180',
            'range_step' => '5',
            'placeholder' => 'degrees',
            'attributes' => ['data-trigger' => 'general']
        ],
        'collage:textoncollage_rotation'
    )
?>
                            </div>
                        </div>
                    </div>
                </div>
                <hr>
                <div class="images_settings flex flex-col gap-4">
                    <div id="layout_containers" class="flex gap-4 overflow-x-auto">
                        <?php for ($i = 0; $i < count($demoImages); $i++) {
                            $hidden_class = 'hidden';
                            if ($i == 0) {
                                $hidden_class = '';
                            }
                            $computed_style = 'background-image: linear-gradient(rgba(255,255,255,.5), rgba(255,255,255,.5)), url(\'' . PathUtility::getPublicPath($demoImages[$i]) . '\')';
                            $computed_classes = 'image_layout relative p-3 md:p-5 grid grid-cols-[repeat(auto-fit,_minmax(100px,_1fr))] gap-2 bg-cover bg-center min-w-72 h-fit ' . $hidden_class;
                            ?>
                            <div data-picture="picture-<?=$i?>" style="<?=$computed_style?>" class="<?=$computed_classes?>">
                                <div class="remove-image absolute top-1 right-1 z-10">
                                    <button type="button" class="bg-white p-1 rounded-md" onclick="hideImage('picture-<?=$i?>')"><i class="fa fa-minus fa-lg"></i></button>
                                </div>
                                <div>
                                    <?=
                                            AdminInput::renderInput(
                                                [
                                                    'type' => 'text',
                                                    'name' => 'picture-x-position-' . $i,
                                                    'value' => rand(100, 500),
                                                    'placeholder' => 'x position',
                                                    'attributes' => ['data-prop' => 'left', 'data-trigger' => 'image']
                                                ],
                                                'collage:generator:x_position'
                                            )
                            ?>
                                </div>
                                <div>
                                    <?=
                                AdminInput::renderInput(
                                    [
                                        'type' => 'text',
                                        'name' => 'picture-y-position-' . $i,
                                        'value' => rand(100, 500),
                                        'placeholder' => 'y position',
                                        'attributes' => ['data-prop' => 'top', 'data-trigger' => 'image']
                                    ],
                                    'collage:generator:y_position'
                                )
                            ?>
                                </div>
                                <div>
                                    <?=
                                AdminInput::renderInput(
                                    [
                                        'type' => 'text',
                                        'name' => 'picture-width-' . $i,
                                        'value' => 'x*0.5',
                                        'placeholder' => $languageService->translate('image_width'),
                                        'attributes' => ['data-prop' => 'width', 'data-trigger' => 'image']
                                    ],
                                    'collage:generator:image_width'
                                )
                            ?>
                                </div>
                                <div>
                                    <?=
                                AdminInput::renderInput(
                                    [
                                        'type' => 'text',
                                        'name' => 'picture-height-' . $i,
                                        'value' => 'y*0.5',
                                        'placeholder' => $languageService->translate('image_height'),
                                        'attributes' => ['data-prop' => 'height', 'data-trigger' => 'image']
                                    ],
                                    'collage:generator:image_height'
                                )
                            ?>
                                </div>
                                <div>
                                    <?=
                                AdminInput::renderRange(
                                    [
                                        'type' => 'number',
                                        'name' => 'picture-rotation-' . $i,
                                        'value' => '0',
                                        'unit' => 'degrees',
                                        'range_min' => '-180',
                                        'range_max' => '180',
                                        'range_step' => '1',
                                        'placeholder' => 'degrees',
                                        'attributes' => ['data-prop' => 'transform', 'data-trigger' => 'image']
                                    ],
                                    'collage:generator:image_rotation'
                                )
                            ?>
                                </div>
                                <div>
                                    <?=
                                AdminInput::renderCheckbox(
                                    [
                                        'name' => 'picture-show-frame-' . $i,
                                        'value' => 'false',
                                        'attributes' => ['data-prop' => 'single_frame', 'data-trigger' => 'image']
                                    ],
                                    'collage:generator:show_single_frame'
                                )
                            ?>
                                </div>
                            </div>
                        <?php } ?>
                    </div>
                    <div>
                        <?= AdminInput::renderCta('add_image', 'addImage') ?>
                    </div>
                </div>
            </div>
            <div class="result_images md:max-h-[75vh] flex-1 relative lg:flex-[3_1_0%] p-4 md:p-8 bg-slate-300">
                <div id="result_canvas" class="relative m-0 left-[50%] top-[50%] right-0 bottom-0 translate-y-[0%] md:translate-y-[-50%] translate-x-[-50%] max-w-full max-h-full shadow-xl">
                    <div id="collage_background" class="absolute h-full">
                        <img class="h-full hidden object-contain object-top" src="" alt="Choose the background">
                    </div>
                    <?php
for ($i = 0; $i < count($demoImages); $i++) {
    $imagePath = PathUtility::getPublicPath($demoImages[$i]);
    $hiddenClass = $i == 0 ? '' : 'hidden';
    echo "<div id='picture-$i' class='absolute overflow-hidden w-full h-full $hiddenClass'>
            <img class='absolute object-left-top rotate-0 max-w-none' data-src='$imagePath'>
            <img class='picture-frame absolute object-left-top rotate-0 max-w-none hidden' />
          </div>";
}
?>
                    <div id="collage_frame" class="absolute h-full w-full">
                        <img class="h-full w-full hidden" src="" alt="Choose the frame">
                    </div>
                    <div id="collage_text" class="absolute h-full font-selected">
                        <div class='relative'>
                            <div class='absolute whitespace-nowrap origin-top-left text-line-1 leading-none'></div>
                            <div class='absolute whitespace-nowrap origin-top-left text-line-2 leading-none'></div>
                            <div class='absolute whitespace-nowrap origin-top-left text-line-3 leading-none'></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <button type="button" onclick="saveConfiguration(defaultSaveAction())" class="absolute left-[50%] translate-x-[-50%] bottom-[-30px] w-20 h-20 rounded-full bg-blue-300 flex flex-row items-center justify-center">
            <i class="fa fa-save fa-2xl"></i>
        </button>
        <form id="configuration_form" action="<?php echo htmlspecialchars($_SERVER['PHP_SELF'], ENT_QUOTES); ?>" method="POST" enctype="multipart/form-data" class="hidden"
            data-error-name="<?= htmlspecialchars($languageService->translate('collage:generator:error_invalid_name'), ENT_QUOTES) ?>"
            data-error-odd="<?= htmlspecialchars($languageService->translate('collage:generator:error_odd_images'), ENT_QUOTES) ?>"
            data-error-name2x="<?= htmlspecialchars($languageService->translate('collage:generator:error_name_2x'), ENT_QUOTES) ?>"
            data-confirm-delete="<?= htmlspecialchars($languageService->translate('collage:generator:confirm_delete'), ENT_QUOTES) ?>"
            data-confirm-discard="<?= htmlspecialchars($languageService->translate('collage:generator:confirm_discard'), ENT_QUOTES) ?>"
            data-can-save="<?= $canSaveInPlace ? '1' : '' ?>">
            <input type="hidden" name="action" value="" />
            <input type="hidden" name="new-configuration" value="" />
            <input type="hidden" name="collage-name" value="" />
            <input type="hidden" name="collage-orientation" value="" />
            <input type="hidden" name="collage-duplicate" value="" />
            <input type="hidden" name="original-ref" value="" />
        </form>
    </div>
    <div class="w-full max-w-xl my-12 border-b border-solid border-white border-opacity-20"></div>
        <div class="w-full max-w-xl rounded-lg py-8 bg-white flex flex-col shadow-xl relative">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 px-4 ">
                <?php
                    echo getMenuBtn(PathUtility::getPublicPath('admin'), 'admin_panel', $config['icons']['admin']);

if (!Collage::usesEditorLayout($config['collage']['layout'], $config['collage']['orientation'])) {
    echo getMenuBtn(PathUtility::getPublicPath('test/collage.php'), 'collageTest', $config['icons']['take_collage'], true);
}

if (isset($_SESSION['auth']) && $_SESSION['auth'] === true) {
    echo getMenuBtn(PathUtility::getPublicPath('login/logout.php'), 'logout', $config['icons']['logout']);
}
?>
            </div>
        </div>
    </div>
</div>
<?php
$assetService = AssetService::getInstance();

include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
echo '<script src="' . $assetService->getUrl('resources/js/admin/generator.js') . '"></script>';

if ($infoMessage !== '') {
    echo '<script>setTimeout(function(){openToast(' . json_encode($infoMessage) . ')},500);</script>';
}
if ($errorMessage !== '') {
    echo '<script>setTimeout(function(){openToast(' . json_encode($errorMessage) . ', "isError", 6000)},500);</script>';
}

include PathUtility::getAbsolutePath('admin/components/footer.admin.php');

?>
