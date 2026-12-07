<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/common.php';
require_once __DIR__ . '/../libs/local.php';

class ScriptDeployment extends IPSModule
{
    use ScriptDeployment\StubsCommonLib;
    use ScriptDeploymentLocalLib;

    private static $semaphoreTM = 5 * 1000;

    private static $TOP_DIR = 'top';
    private static $CUR_DIR = 'cur';
    private static $CHG_DIR = 'chg';
    private static $DICTIONARY_FILE = 'dictionary.json';
    private static $FILE_DIR = 'files';

    private static $FILE_LIST = 'FileList';

    private static $DIFF_TO_CUR = 'DifferenceToCurrent';
    private static $DIFF_TO_TOP = 'DifferenceToTop';

    private static $TOP_ARCHIVE = 'TopArchive';
    private static $CUR_ARCHIVE = 'CurrentArchive';

    private $SemaphoreID;

    public function __construct(string $InstanceID)
    {
        parent::__construct($InstanceID);

        $this->CommonConstruct(__DIR__);
        $this->SemaphoreID = __CLASS__ . '_' . $InstanceID;
    }

    public function __destruct()
    {
        $this->CommonDestruct();
    }

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyBoolean('module_disable', false);

        $this->RegisterPropertyString('package_name', '');
        $this->RegisterPropertyString('path', '');

        $this->RegisterPropertyString('url', '');
        $this->RegisterPropertyString('update_time', '{"hour":0,"minute":0,"second":0}');

        $this->RegisterPropertyString('mapping_function', 'GetLocalConfig');

        $this->RegisterPropertyString('repository_path', '');
        $this->RegisterPropertyString('source_categories', json_encode([]));
        $this->RegisterPropertyString('excluded_objects', json_encode([]));

        $this->RegisterAttributeString('UpdateInfo', json_encode([]));
        $this->RegisterAttributeString('ModuleStats', json_encode([]));

        $this->InstallVarProfiles(false);

        $this->RegisterTimer('CheckTimer', 0, 'IPS_RequestAction(' . $this->InstanceID . ', "PerformCheck", "");');

        $this->RegisterMessage(0, IPS_KERNELMESSAGE);
    }

    public function MessageSink($timestamp, $senderID, $message, $data)
    {
        parent::MessageSink($timestamp, $senderID, $message, $data);

        if ($message == IPS_KERNELMESSAGE && $data[0] == KR_READY) {
            $module_disable = $this->ReadPropertyBoolean('module_disable');
            if ($module_disable == false) {
                $this->SetCheckTimer();
            }
        }
    }

    private function CheckModuleConfiguration()
    {
        $r = [];

        $package_name = $this->ReadPropertyString('package_name');
        if ($package_name == '') {
            $this->SendDebug(__FUNCTION__, '"package_name" is missing', 0);
            $r[] = $this->Translate('Package name must be specified');
        }

        $path = $this->ReadPropertyString('path');
        if ($path == '') {
            $this->SendDebug(__FUNCTION__, '"path" is missing', 0);
            $r[] = $this->Translate('Local path must be specified');
        }

        return $r;
    }

    private function CheckModuleUpdate(array $oldInfo, array $newInfo)
    {
        $r = [];

        return $r;
    }

    private function CompleteModuleUpdate(array $oldInfo, array $newInfo)
    {
        return '';
    }

    private function SetReferences()
    {
        $this->MaintainReferences();

        foreach ($this->GetSourceCategories() as $catID) {
            $this->RegisterReference($catID);
        }
        foreach ($this->GetExcludedObjects() as $objID) {
            if (IPS_ObjectExists($objID)) {
                $this->RegisterReference($objID);
            }
        }

        $files = $this->ReadFileList();
        foreach ($files as $file) {
            $scriptID = $file['id'];
            if ($this->IsValidID($scriptID)) {
                $this->RegisterReference($scriptID);
            }
        }
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->SetReferences();

        if ($this->CheckPrerequisites() != false) {
            $this->MaintainTimer('CheckTimer', 0);
            $this->MaintainStatus(self::$IS_INVALIDPREREQUISITES);
            return;
        }

        if ($this->CheckUpdate() != false) {
            $this->MaintainTimer('CheckTimer', 0);
            $this->MaintainStatus(self::$IS_UPDATEUNCOMPLETED);
            return;
        }

        if ($this->CheckConfiguration() != false) {
            $this->MaintainTimer('CheckTimer', 0);
            $this->MaintainStatus(self::$IS_INVALIDCONFIG);
            return;
        }

        $vpos = 1;

        $this->MaintainVariable('State', $this->Translate('State'), VARIABLETYPE_INTEGER, 'ScriptDeployment.State', $vpos++, true);
        $this->MaintainVariable('Timestamp', $this->Translate('Timestamp of last adjustment'), VARIABLETYPE_INTEGER, '~UnixTimestamp', $vpos++, true);

        $vpos = 100;
        $this->MaintainMedia(self::$FILE_LIST, $this->Translate('List of scripts'), MEDIATYPE_DOCUMENT, '.txt', false, $vpos++, true);
        $this->MaintainMedia(self::$DIFF_TO_CUR, $this->Translate('Local changes'), MEDIATYPE_DOCUMENT, '.txt', false, $vpos++, true);
        $this->MaintainMedia(self::$DIFF_TO_TOP, $this->Translate('Changes to the latest version'), MEDIATYPE_DOCUMENT, '.txt', false, $vpos++, true);
        $this->MaintainMedia(self::$CUR_ARCHIVE, $this->Translate('Archive of the local version'), MEDIATYPE_DOCUMENT, '.zip', false, $vpos++, true);
        $this->MaintainMedia(self::$TOP_ARCHIVE, $this->Translate('Archive of the new version'), MEDIATYPE_DOCUMENT, '.zip', false, $vpos++, true);

        $package_name = $this->ReadPropertyString('package_name');
        $this->SetSummary($package_name);

        $module_disable = $this->ReadPropertyBoolean('module_disable');
        if ($module_disable) {
            $this->MaintainTimer('CheckTimer', 0);
            $this->MaintainStatus(IS_INACTIVE);
            return;
        }

        $this->MaintainStatus(IS_ACTIVE);

        if (IPS_GetKernelRunlevel() == KR_READY) {
            $this->SetCheckTimer();
        }
    }

    private function GetFormElements()
    {
        $formElements = $this->GetCommonFormElements('Script deployment');

        if ($this->GetStatus() == self::$IS_UPDATEUNCOMPLETED) {
            return $formElements;
        }

        $formElements[] = [
            'type'    => 'CheckBox',
            'name'    => 'module_disable',
            'caption' => 'Disable instance',
        ];

        $formElements[] = [
            'name'    => 'package_name',
            'type'    => 'ValidationTextBox',
            'caption' => 'Package name',
        ];

        $formElements[] = [
            'name'    => 'path',
            'type'    => 'ValidationTextBox',
            'caption' => 'Local path'
        ];

        $formElements[] = [
            'name'    => 'url',
            'type'    => 'ValidationTextBox',
            'width'   => '80%',
            'caption' => 'URL to download zip archive',
        ];

        $formElements[] = [
            'name'    => 'update_time',
            'type'    => 'SelectTime',
            'caption' => 'Time for the cyclical check',
        ];

        $formElements[] = [
            'type'    => 'ValidationTextBox',
            'name'    => 'mapping_function',
            'width'   => '300px',
            'caption' => 'Function for mapping of keyword to value',
        ];

        $formElements[] = [
            'type'      => 'ExpansionPanel',
            'caption'   => 'Source system (maintenance of the repository)',
            'expanded'  => false,
            'items'     => [
                [
                    'type'    => 'Label',
                    'caption' => 'Only on the system where the scripts are developed: path of the local clone of the repository; commit and push are done manually',
                ],
                [
                    'name'    => 'repository_path',
                    'type'    => 'ValidationTextBox',
                    'width'   => '80%',
                    'caption' => 'Path to the repository (clone)',
                ],
                [
                    'type'     => 'List',
                    'name'     => 'source_categories',
                    'caption'  => 'Categories with the scripts of the package (including subcategories)',
                    'rowCount' => 3,
                    'add'      => true,
                    'delete'   => true,
                    'columns'  => [
                        [
                            'name'    => 'categoryID',
                            'caption' => 'Category',
                            'width'   => 'auto',
                            'add'     => 0,
                            'edit'    => [
                                'type' => 'SelectCategory',
                            ],
                        ],
                    ],
                ],
                [
                    'type'     => 'List',
                    'name'     => 'excluded_objects',
                    'caption'  => 'Excluded scripts or categories',
                    'rowCount' => 10,
                    'add'      => true,
                    'delete'   => true,
                    'columns'  => [
                        [
                            'name'    => 'objectID',
                            'caption' => 'Object',
                            'width'   => 'auto',
                            'add'     => 0,
                            'edit'    => [
                                'type' => 'SelectObject',
                            ],
                        ],
                    ],
                ],
            ],
        ];

        return $formElements;
    }

    private function state_names()
    {
        $names = [
            'added',
            'removed',
            'lost',
            'moved',
            'orphan',
            'missing',
            'modified',
            'renamed',
            'outdated',
            'unknown',
        ];

        return $names;
    }

    private function state2text($state)
    {
        $map = [
            'added'    => 'added to repository',
            'removed'  => 'deleted in repository',
            'lost'     => 'missing in repository',
            'moved'    => 'local moved',
            'orphan'   => 'parent missing',
            'missing'  => 'local missing',
            'modified' => 'local modified',
            'renamed'  => 'local renamed',
            'outdated' => 'updateable',
            'unknown'  => 'keyword/value missing',
        ];

        if (isset($map[$state])) {
            return $this->Translate($map[$state]);
        }
        return $state;
    }

    private function build_state($file)
    {
        $state = [];
        foreach ($this->state_names() as $name) {
            if (isset($file[$name]) && $file[$name] !== false) {
                $state[] = $this->state2text($name);
            }
        }
        if ($state == []) {
            $state[] = 'ok';
        }
        return implode(', ', $state);
    }

    private function build_states($file)
    {
        $states = [];
        foreach ($this->state_names() as $name) {
            if (isset($file[$name]) && $file[$name] !== false) {
                $states[] = [
                    'name'  => $this->state2text($name),
                    'info'  => ($file[$name] !== true ? $file[$name] : ''),
                ];
            }
        }
        if ($states == []) {
            $states[] = [
                'name'  => 'ok',
                'info'  => '',
            ];
        }
        return $states;
    }

    private function build_values_FileList()
    {
        $files = $this->ReadFileList();

        $values = [];
        foreach ($files as $file) {
            $values[] = [
                'filename' => $file['filename'],
                'name'     => $file['name'],
                'location' => $file['location'],
                'path'     => $file['location'] . '\\' . $file['name'],
                'id'       => $this->IsValidID($file['id']) ? ('#' . $file['id']) : '',
                'state'    => $this->build_state($file),
                'states'   => $this->build_states($file),
            ];
        }
        return $values;
    }

    private function GetFormActions()
    {
        $formActions = [];

        if ($this->GetStatus() == self::$IS_UPDATEUNCOMPLETED) {
            $formActions[] = $this->GetCompleteUpdateFormAction();

            $formActions[] = $this->GetInformationFormAction();
            $formActions[] = $this->GetReferencesFormAction();
            $formActions[] = $this->GetModuleActivityFormAction();

            return $formActions;
        }

        $formActions[] = [
            'type'    => 'Button',
            'caption' => 'Perform check',
            'onClick' => 'IPS_RequestAction($id, "PerformCheck", ""); IPS_RequestAction($id, "ReloadForm", "");',
        ];

        $topPath = $this->getSubPath(self::$TOP_DIR);
        $topDict = $this->readDictonary($topPath);
        $curPath = $this->getSubPath(self::$CUR_DIR);
        $curDict = $this->readDictonary($curPath);

        $values = $this->build_values_FileList();
        $n_values = count($values) > 0 ? min(count($values), 20) : 1;

        $curVersion = $curDict['version'] ?? '';
        $curTimestamp = isset($curDict['tstamp']) ? date('d.m.Y H:i:s', (int) $curDict['tstamp']) : '';
        $topVersion = $topDict['version'] ?? '';
        $topTimestamp = isset($topDict['tstamp']) ? date('d.m.Y H:i:s', (int) $topDict['tstamp']) : '';

        $files = $this->ReadFileList();
        $counts = $this->count_state($files);
        $cs = [];
        foreach ($this->state_names() as $name) {
            if (isset($counts[$name]) && $counts[$name] > 0) {
                $cs[] = $this->state2text($name) . '=' . $counts[$name];
            }
        }
        $s = count($cs) ? implode(', ', $cs) : 'ok';

        $formActions[] = [
            'type'    => 'RowLayout',
            'items'   => [
                [
                    'type'    => 'ColumnLayout',
                    'items'   => [
                        [
                            'type'    => 'Label',
                            'caption' => 'Installed version',
                        ],
                        [
                            'type'    => 'Label',
                            'caption' => 'Repository version',
                        ],
                        [
                            'type'    => 'Label',
                            'caption' => 'Total state',
                        ],
                    ],
                ],
                [
                    'type'    => 'ColumnLayout',
                    'items'   => [
                        [
                            'type'    => 'Label',
                            'name'    => 'CurVersion',
                            'caption' => $curVersion . ' (' . $curTimestamp . ')',
                        ],
                        [
                            'type'    => 'Label',
                            'name'    => 'TopVersion',
                            'caption' => $topVersion . ' (' . $topTimestamp . ')',
                        ],
                        [
                            'type'    => 'Label',
                            'name'    => 'TotalState',
                            'caption' => $s,
                        ],
                    ],
                ],
            ],
        ];

        $onClick_FileList = 'IPS_RequestAction($id, "UpdateFormField_FileList", json_encode($FileList));';
        $formActions[] = [
            'type'     => 'List',
            'name'     => self::$FILE_LIST,
            'columns'  => [
                [
                    'name'     => 'path',
                    'width'    => 'auto',
                    'caption'  => 'Path',
                    'onClick'  => $onClick_FileList,
                ],
                [
                    'name'     => 'state',
                    'width'    => '250px',
                    'caption'  => 'State',
                    'onClick'  => $onClick_FileList,
                ],
                [
                    'name'     => 'filename',
                    'width'    => '300px',
                    'caption'  => 'Filename',
                    'onClick'  => $onClick_FileList,
                ],
                [
                    'name'     => 'id',
                    'width'    => '80px',
                    'caption'  => 'ObjectID',
                    'onClick'  => $onClick_FileList,
                ],
            ],
            'add'      => false,
            'delete'   => false,
            'values'   => $values,
            'rowCount' => $n_values,
            'caption'  => 'Deployed scripts',
        ];
        $formActions[] = [
            'type'    => 'RowLayout',
            'items'   => [
                [
                    'type'     => 'OpenObjectButton',
                    'objectID' => 0,
                    'visible'  => false,
                    'name'     => 'openObject_FileList',
                    'caption'  => 'Open script',
                ],
                [
                    'type'     => 'PopupButton',
                    'caption'  => 'Show item',
                    'name'     => 'ShowItem',
                    'visible'  => false,
                    'popup'    => [
                        'caption'   => 'Show item',
                        'items'     => [
                            [
                                'type'     => 'List',
                                'name'     => 'ShowItem_List',
                                'columns'  => [
                                    [
                                        'name'     => 'title',
                                        'width'    => '100px',
                                        'caption'  => 'Title',
                                    ],
                                    [
                                        'name'     => 'value',
                                        'width'    => 'auto',
                                        'caption'  => 'Value',
                                    ],
                                ],
                                'add'      => false,
                                'delete'   => false,
                                'values'   => [],
                                'rowCount' => 1
                            ],
                        ],
                        'closeCaption' => 'Cancel',
                    ],
                ],
                [
                    'type'     => 'PopupButton',
                    'caption'  => 'Show changes',
                    'name'     => 'ShowDiff',
                    'visible'  => false,
                    'popup'    => [
                        'caption'   => 'Show changes',
                        'items'     => [
                            [
                                'type'     => 'List',
                                'name'     => 'ShowDiff_List',
                                'columns'  => [
                                    [
                                        'name'     => 'line',
                                        'width'    => 'auto',
                                        'caption'  => 'Changes',
                                    ],
                                ],
                                'add'      => false,
                                'delete'   => false,
                                'values'   => [],
                                'rowCount' => 25,
                            ],
                        ],
                        'closeCaption' => 'Close',
                    ],
                ],
                [
                    'type'     => 'PopupButton',
                    'name'     => 'connectScript_Popup',
                    'visible'  => false,
                    'popup'    => [
                        'caption'   => 'Connect script',
                        'items'     => [
                            [
                                'type'     => 'ValidationTextBox',
                                'name'     => 'connectScript_Filename',
                                'value'    => '',
                                'width'    => '100px',
                                'enabled'  => false,
                                'caption'  => 'Filename',
                            ],
                            [
                                'type'     => 'ValidationTextBox',
                                'name'     => 'connectScript_Name',
                                'value'    => '',
                                'width'    => '200px',
                                'enabled'  => false,
                                'caption'  => 'Name',
                            ],
                            [
                                'type'     => 'ValidationTextBox',
                                'name'     => 'connectScript_Location',
                                'value'    => '',
                                'width'    => '600px',
                                'enabled'  => false,
                                'caption'  => 'Target location',
                            ],
                            [
                                'type'     => 'SelectScript',
                                'name'     => 'connectScript_ScriptID',
                                'value'    => 0,
                                'width'    => '600px',
                                'caption'  => 'Script'
                            ],
                            [
                                'type'     => 'CheckBox',
                                'name'     => 'connectScript_AdjustLocation',
                                'value'    => true,
                                'caption'  => 'Adjust location of script'
                            ],
                        ],
                        'buttons' => [
                            [
                                'type'    => 'Button',
                                'caption' => 'Connect',
                                'onClick' => 'IPS_RequestAction($id, "ConnectScript", json_encode(["scriptID" => $connectScript_ScriptID, "filename" => $connectScript_Filename, "location" => $connectScript_Location, "adjustLocation" => $connectScript_AdjustLocation]));',
                            ],
                        ],
                        'closeCaption' => 'Cancel',
                    ],
                    'caption' => 'Connect script',
                ],
                [
                    'type'     => 'Button',
                    'caption'  => 'Delete item',
                    'name'     => 'DeleteItem',
                    'visible'  => false,
                    'onClick'  => 'IPS_RequestAction($id, "DeleteItem", json_encode(["filename" => $FileList["filename"]]));',
                ],
            ],
        ];
        $formActions[] = [
            'type'    => 'RowLayout',
            'items'   => [
                [
                    'type'    => 'Button',
                    'caption' => 'Search missing',
                    'onClick' => 'IPS_RequestAction($id, "SearchMissing", ""); IPS_RequestAction($id, "Refresh_FileList", "");',
                ],
                [
                    'type'    => 'Button',
                    'caption' => 'Perform adjustment',
                    'onClick' => 'IPS_RequestAction($id, "PerformAdjustment", ""); IPS_RequestAction($id, "Refresh_FileList", "");',
                ],
            ],
        ];

        $opts = [
            [
                'caption' => 'content of top level',
                'value'   => self::$TOP_DIR,
            ],
        ];
        @$mediaID = $this->GetIDForIdent('CurrentArchive');
        if ($mediaID == false) {
            $opts[] = [
                'caption' => 'content of current used version',
                'value'   => self::$CUR_DIR,
            ];
        }

        $formActions[] = [
            'type'     => 'PopupButton',
            'caption'  => 'Load zip archive',
            'popup'    => [
                'caption'   => 'Load zip archive to media object',
                'items'     => [
                    [
                        'type'    => 'Select',
                        'name'    => 'Load_Destination',
                        'caption' => 'Destination',
                        'options' => $opts,
                    ],
                    [
                        'type'    => 'SelectFile',
                        'caption' => 'ZIP archive',
                        'name'    => 'Load_Content',
                    ],
                ],
                'buttons' => [
                    [
                        'caption' => 'Load',
                        'onClick' => 'IPS_RequestAction($id, "Save2Media", json_encode([ "ident" => $Load_Destination, "content" => $Load_Content ]));',
                    ],
                ],
                'closeCaption' => 'Cancel',
            ],
        ];

        if ($this->IsSourceSystem()) {
            $formActions[] = $this->GetSourceFormAction();
        }

        $formActions[] = [
            'type'      => 'ExpansionPanel',
            'caption'   => 'Expert area',
            'expanded'  => false,
            'items'     => [
                $this->GetInstallVarProfilesFormItem(),
            ],
        ];

        $formActions[] = $this->GetInformationFormAction(true);
        $formActions[] = $this->GetReferencesFormAction();
        $formActions[] = $this->GetModuleActivityFormAction();

        return $formActions;
    }

    private function GetSourceFormAction()
    {
        // Inhalt der Listen wird beim Aufklappen ermittelt (wie bei den Referenzen in CommonStubs)
        $onClick_Candidates = 'IPS_RequestAction($id, "SelectCandidate", json_encode($SourceCandidates));';
        $onClick_Differences = 'IPS_RequestAction($id, "SelectDifference", json_encode($SourceDifferences));';

        $items = [
            [
                'type'    => 'Button',
                'caption' => 'Check source',
                'onClick' => 'IPS_RequestAction($id, "CheckSource", "");',
            ],
            [
                'type'     => 'List',
                'name'     => 'SourceDifferences',
                'caption'  => 'Differences between scripts and repository',
                'columns'  => [
                    [
                        'name'     => 'path',
                        'width'    => 'auto',
                        'caption'  => 'Path',
                        'onClick'  => $onClick_Differences,
                    ],
                    [
                        'name'     => 'state',
                        'width'    => '250px',
                        'caption'  => 'State',
                        'onClick'  => $onClick_Differences,
                    ],
                    [
                        'name'     => 'info',
                        'width'    => '300px',
                        'caption'  => 'New value',
                        'onClick'  => $onClick_Differences,
                    ],
                    [
                        'name'     => 'filename',
                        'width'    => '250px',
                        'caption'  => 'Filename',
                        'onClick'  => $onClick_Differences,
                    ],
                    [
                        'name'     => 'id',
                        'width'    => '80px',
                        'caption'  => 'ObjectID',
                        'onClick'  => $onClick_Differences,
                    ],
                ],
                'add'      => false,
                'delete'   => false,
                'values'   => [],
                'rowCount' => 1,
            ],
            [
                'type'    => 'RowLayout',
                'items'   => [
                    [
                        'type'     => 'Button',
                        'name'     => 'SourceDifferences_Delete',
                        'caption'  => 'Delete entry',
                        'visible'  => false,
                        'confirm'  => 'Delete the entry from the list of scripts? The script itself remains unchanged.',
                        'onClick'  => 'IPS_RequestAction($id, "DeleteSourceEntry", json_encode($SourceDifferences));',
                    ],
                    [
                        'type'     => 'Button',
                        'name'     => 'SourceDifferences_Unmark',
                        'caption'  => 'Remove mark',
                        'visible'  => false,
                        'onClick'  => 'IPS_RequestAction($id, "MarkCandidate", json_encode(["id" => $SourceDifferences["objid"], "filename" => "", "mark" => false]));',
                    ],
                ],
            ],
            [
                'type'     => 'List',
                'name'     => 'SourceCandidates',
                'caption'  => 'Scripts not yet in the package',
                'columns'  => [
                    [
                        'name'     => 'path',
                        'width'    => 'auto',
                        'caption'  => 'Path',
                        'onClick'  => $onClick_Candidates,
                    ],
                    [
                        'name'     => 'filename',
                        'width'    => '250px',
                        'caption'  => 'Filename',
                        'onClick'  => $onClick_Candidates,
                    ],
                    [
                        'name'     => 'state',
                        'width'    => '200px',
                        'caption'  => 'State',
                        'onClick'  => $onClick_Candidates,
                    ],
                    [
                        'name'     => 'id',
                        'width'    => '80px',
                        'caption'  => 'ObjectID',
                        'onClick'  => $onClick_Candidates,
                    ],
                ],
                'add'      => false,
                'delete'   => false,
                'values'   => [],
                'rowCount' => 1,
            ],
            [
                'type'    => 'RowLayout',
                'items'   => [
                    [
                        'type'     => 'PopupButton',
                        'name'     => 'Candidate_Popup',
                        'caption'  => 'Add script to package',
                        'visible'  => false,
                        'popup'    => [
                            'caption'   => 'Add script to package',
                            'items'     => [
                                [
                                    'type'     => 'NumberSpinner',
                                    'name'     => 'Candidate_ID',
                                    'value'    => 0,
                                    'visible'  => false,
                                ],
                                [
                                    'type'     => 'ValidationTextBox',
                                    'name'     => 'Candidate_Path',
                                    'caption'  => 'Script',
                                    'value'    => '',
                                    'width'    => '800px',
                                    'enabled'  => false,
                                ],
                                [
                                    'type'     => 'ValidationTextBox',
                                    'name'     => 'Candidate_Filename',
                                    'value'    => '',
                                    'width'    => '400px',
                                    'caption'  => 'Filename (empty = suggestion)',
                                ],
                            ],
                            'buttons' => [
                                [
                                    'caption' => 'Mark for adding',
                                    'onClick' => 'IPS_RequestAction($id, "MarkCandidate", json_encode(["id" => $Candidate_ID, "filename" => $Candidate_Filename, "mark" => true]));',
                                ],
                            ],
                            'closeCaption' => 'Cancel',
                        ],
                    ],
                    [
                        'type'    => 'Button',
                        'caption' => 'Transfer to repository',
                        'confirm' => 'Write the changed and the marked scripts to the repository?',
                        'onClick' => 'IPS_RequestAction($id, "TransferToRepository", "");',
                    ],
                ],
            ],
        ];

        return [
            'type'     => 'ExpansionPanel',
            'caption'  => 'Source system: maintenance of the repository',
            'items'    => [
                [
                    'type'    => 'ColumnLayout',
                    'items'   => $items,
                ],
            ],
            'expanded' => false,
            'onClick'  => 'IPS_RequestAction($id, "CheckSource", "");',
        ];
    }

    private function DeleteItem(string $filename)
    {
        $msgFileV = [];

        $newFiles = [];
        $files = $this->ReadFileList();
        foreach ($files as $index => $file) {
            $msgV = $msgFileV[$file['filename']]['msgV'] ?? [];

            if ($file['filename'] != $filename) {
                $newFiles[] = $file;
            } else {
                $msgV[] = 'delete item';
                $msgFileV[$file['filename']] = ['file' => $file, 'msgV' => $msgV];
            }
        }
        foreach ($msgFileV as $msgFile) {
            $this->SendDebug(__FUNCTION__, $this->printFile($msgFile['file']) . ' => ' . implode(', ', $msgFile['msgV']), 0);
        }

        $this->WriteFileList($newFiles);

        IPS_RequestAction($this->InstanceID, 'Refresh_FileList', '');
        return true;
    }

    private function ConnectScript(int $scriptID, string $filename, string $location, bool $adjustLocation)
    {
        $this->SendDebug(__FUNCTION__, 'scriptID=' . $scriptID . ', filename=' . $filename . ', adjustLocation=' . $this->bool2str($adjustLocation) . ', location=' . $location, 0);

        if ($scriptID != 1) {
            if ($this->IsValidID($scriptID) == false) {
                $this->SendDebug(__FUNCTION__, 'ID ' . $scriptID . ' is invalid', 0);
                $msg = $this->TranslateFormat('ID "{$scriptID}" is invalid', ['{$scriptID}' => $scriptID]);
                $this->PopupMessage($msg);
                return false;
            }
            if (IPS_ObjectExists($scriptID) == false) {
                $this->SendDebug(__FUNCTION__, 'no object with ID ' . $scriptID, 0);
                $msg = $this->TranslateFormat('No object with ID "{$scriptID}"', ['{$scriptID}' => $scriptID]);
                $this->PopupMessage($msg);
                return false;
            }
            if (IPS_ScriptExists($scriptID) == false) {
                $this->SendDebug(__FUNCTION__, 'object with ID ' . $scriptID . ' is not a script', 0);
                $msg = $this->TranslateFormat('Object with ID "{$scriptID}" is not a script', ['{$scriptID}' => $scriptID]);
                $this->PopupMessage($msg);
                return false;
            }

            if ($adjustLocation) {
                $parents = $this->Location2ParentChain($location, true);
                if ($parents === false) {
                    $this->SendDebug(__FUNCTION__, 'unable to resolve location "' . $location . '"', 0);
                    $msg = $this->TranslateFormat('Unable to resolve location "{$location}"', ['{$location}' => $location]);
                    $this->PopupMessage($msg);
                    return false;
                }
                $parID = $parents[0];
                if (IPS_SetParent($scriptID, $parID) == false) {
                    $this->SendDebug(__FUNCTION__, 'unable to set parent ' . $parID . ' to script ' . $scriptID, 0);
                    $msg = $this->Translate('Unable to set parent');
                    $this->PopupMessage($msg);
                    return false;
                }
            }
        }

        $msgFileV = [];

        $files = $this->ReadFileList();
        foreach ($files as $index => $file) {
            $msgV = $msgFileV[$file['filename']]['msgV'] ?? [];

            if ($file['filename'] != $filename) {
                continue;
            }
            if ($this->IsValidID($scriptID) == false) {
                $file['id'] = 0;
                $file['missing'] = true;
                $msgV[] = 'disconnect';
                $this->AddModuleActivity('manual disconnected "' . $filename . '" from script ' . $scriptID, 0);
            } else {
                $file['id'] = $scriptID;
                $file['missing'] = false;
                $msgV[] = 'connect';
                if ($adjustLocation) {
                    $file['orphan'] = false;
                    $file['moved'] = false;
                    $msgV[] = 'adjust location';
                }
                $this->AddModuleActivity('manual connected "' . $filename . '" to script ' . $scriptID, 0);
            }
            $file['added'] = false;
            $files[$index] = $file;

            $msgFileV[$file['filename']] = ['file' => $file, 'msgV' => $msgV];
        }

        foreach ($msgFileV as $msgFile) {
            $this->SendDebug(__FUNCTION__, $this->printFile($msgFile['file']) . ' => ' . implode(', ', $msgFile['msgV']), 0);
        }

        $this->WriteFileList($files);

        IPS_RequestAction($this->InstanceID, 'Refresh_FileList', '');
        return true;
    }

    private function SetCheckTimer()
    {
        $now = time();
        $update_time = json_decode($this->ReadPropertyString('update_time'), true);
        $fmt = sprintf('d.m.Y %02d:%02d:%02d', (int) $update_time['hour'], (int) $update_time['minute'], (int) $update_time['second']);
        $next_tstamp = strtotime(date($fmt, $now));
        if ($next_tstamp <= $now) {
            $next_tstamp += 86400;
        }
        $sec = $next_tstamp - $now;
        $this->MaintainTimer('CheckTimer', $sec * 1000);
    }

    private function SyncRepository($subdir)
    {
        $this->SendDebug(__FUNCTION__, 'subdir=' . $subdir, 0);

        $basePath = $this->getBasePath();
        $path = $this->getSubPath($subdir);

        switch ($subdir) {
            case self::$TOP_DIR:
                $ident = self::$TOP_ARCHIVE;
                break;
            case self::$CUR_DIR:
                $ident = self::$CUR_ARCHIVE;
                break;
            case self::$CHG_DIR:
                $ident = self::$CUR_ARCHIVE;
                break;
            default:
                $this->SendDebug(__FUNCTION__, 'unsupported subdir ' . $subdir, 0);
                return false;
        }

        @$mediaID = $this->GetIDForIdent($ident);
        if ($mediaID != false) {
            $media = IPS_GetMedia($mediaID);
            $zipPath = IPS_GetKernelDir() . $media['MediaFile'];
            if (file_exists($zipPath) == false || filesize($zipPath) == 0) {
                @$mediaID = false;
            }
        }
        if ($mediaID == false && $subdir != self::$TOP_DIR) {
            @$mediaID = $this->GetIDForIdent(self::$TOP_ARCHIVE);
        }
        if ($mediaID == false) {
            $this->SendDebug(__FUNCTION__, 'no archive found for subdir ' . $subdir, 0);
            return false;
        }
        $media = IPS_GetMedia($mediaID);
        $zipPath = IPS_GetKernelDir() . $media['MediaFile'];

        if ($this->changeDir($basePath) == false) {
            return false;
        }

        $zip = new ZipArchive();
        $ret = @$zip->open($zipPath);
        if ($ret !== true) {
            if ($ret !== false) {
                $zip_errors = [
                    ZipArchive::ER_EXISTS => 'file already exists',
                    ZipArchive::ER_INCONS => 'archive ist inconsistent',
                    ZipArchive::ER_INVAL  => 'invalid archive',
                    ZipArchive::ER_MEMORY => 'memory error',
                    ZipArchive::ER_NOENT  => 'no such file',
                    ZipArchive::ER_NOZIP  => 'is no archive',
                    ZipArchive::ER_OPEN   => 'unable to open',
                    ZipArchive::ER_READ   => 'read error',
                    ZipArchive::ER_SEEK   => 'positioning error',
                ];
                $err = ' , error=' . ($zip_errors[$ret] ?? '#' . $ret);
            } else {
                $err = '';
            }
            $this->SendDebug(__FUNCTION__, 'unable to open zip archive "' . $zipPath . '"' . $err, 0);
            return false;
        }

        $filename = @$zip->getNameIndex(0);
        if ($filename === false) {
            $this->SendDebug(__FUNCTION__, 'unable to get first filename from zip archive "' . $zipPath . '"', 0);
            return false;
        }
        $targetPath = $basePath . DIRECTORY_SEPARATOR . basename($filename);

        if (file_exists($targetPath)) {
            $this->SendDebug(__FUNCTION__, 'remove directory ' . $targetPath, 0);
            if ($this->rmDir($targetPath) == false) {
                $zip->close();
                return false;
            }
        }

        if (file_exists($path)) {
            $this->SendDebug(__FUNCTION__, 'remove directory ' . $path, 0);
            if ($this->rmDir($path) == false) {
                $zip->close();
                return false;
            }
        }

        $this->SendDebug(__FUNCTION__, 'extract ' . $zipPath . ' (' . $subdir . ')', 0);
        $r = @$zip->extractTo($basePath);
        if ($r === false) {
            $this->SendDebug(__FUNCTION__, 'unable to extract zip archive "' . $zipPath . '"', 0);
            return false;
        }
        $zip->close();

        if (rename($targetPath, $path) == false) {
            $this->SendDebug(__FUNCTION__, 'unable to rename directory ' . $targetPath . ' to ' . $path, 0);
            return false;
        }

        return true;
    }

    private function PerformCheck()
    {
        if ($this->CheckStatus() == self::$STATUS_INVALID) {
            $this->SendDebug(__FUNCTION__, $this->GetStatusText() . ' => skip', 0);
            return;
        }

        // nächste zyklische Prüfung unabhängig vom Ergebnis dieser Prüfung
        $this->SetCheckTimer();

        if (IPS_SemaphoreEnter($this->SemaphoreID, self::$semaphoreTM) == false) {
            $this->SendDebug(__FUNCTION__, 'repository is locked', 0);
            return false;
        }

        $url = $this->ReadPropertyString('url');
        if ($url != '') {
            $content = $this->DownloadArchive($url);
            if ($content !== false) {
                $this->SetMediaContent(self::$TOP_ARCHIVE, $content);
            }
        }

        $path = $this->ReadPropertyString('path');
        $basePath = $this->getBasePath();
        $topPath = $this->getSubPath(self::$TOP_DIR);
        $curPath = $this->getSubPath(self::$CUR_DIR);

        $dirs = [$path, $basePath, $topPath, $curPath];
        foreach ($dirs as $dir) {
            if ($this->checkDir($dir, true) == false) {
                $this->SetValue('State', self::$STATE_FAULTY);
                IPS_SemaphoreLeave($this->SemaphoreID);
                return false;
            }
        }

        if ($this->SyncRepository(self::$TOP_DIR) == false) {
            $this->SetValue('State', self::$STATE_FAULTY);
            IPS_SemaphoreLeave($this->SemaphoreID);
            return false;
        }
        if ($this->changeDir($topPath) == false) {
            $this->SetValue('State', self::$STATE_FAULTY);
            IPS_SemaphoreLeave($this->SemaphoreID);
            return false;
        }

        if ($this->SyncRepository(self::$CUR_DIR) == false) {
            $this->SetValue('State', self::$STATE_FAULTY);
            IPS_SemaphoreLeave($this->SemaphoreID);
            return false;
        }
        if ($this->changeDir($curPath) == false) {
            $this->SetValue('State', self::$STATE_FAULTY);
            IPS_SemaphoreLeave($this->SemaphoreID);
            return false;
        }

        $msgFileV = [];
        $ret = $this->CheckFileList($msgFileV);
        foreach ($msgFileV as $msgFile) {
            $this->SendDebug(__FUNCTION__, $this->printFile($msgFile['file']) . ' => ' . implode(', ', $msgFile['msgV']), 0);
        }

        $state = $ret ? $this->GetState4FileList() : self::$STATE_FAULTY;
        $this->SetValue('State', $state);

        $this->SetValue('Timestamp', time());

        IPS_SemaphoreLeave($this->SemaphoreID);

        return $ret;
    }

    private function DownloadArchive($url)
    {
        $this->SendDebug(__FUNCTION__, 'update from ' . $this->MaskUrl($url), 0);

        $ctx = stream_context_create([
            'http' => [
                'timeout'       => 60,
                'ignore_errors' => true,
            ],
        ]);
        $time_start = microtime(true);
        $content = @file_get_contents($url, false, $ctx);
        $duration = round(microtime(true) - $time_start, 2);

        $httpcode = 0;
        foreach ((array) ($http_response_header ?? []) as $h) {
            if (preg_match('#^HTTP/\S+\s+([0-9]{3})#', $h, $r) === 1) {
                $httpcode = (int) $r[1]; // nach Weiterleitungen gilt der letzte Status
            }
        }
        $size = is_string($content) ? strlen($content) : 0;
        $this->SendDebug(__FUNCTION__, ' => httpcode=' . $httpcode . ', size=' . $size . ', duration=' . $duration . 's', 0);

        if ($content === false || $httpcode != 200) {
            $err = $content === false ? 'download failed' : 'got http-code ' . $httpcode;
            $this->SendDebug(__FUNCTION__, $err . ' => keep previous archive', 0);
            $this->AddModuleActivity('download failed (' . $err . ')', 0);
            return false;
        }
        if (substr($content, 0, 4) != "PK\x03\x04") {
            $this->SendDebug(__FUNCTION__, 'content is not a zip archive => keep previous archive', 0);
            $this->AddModuleActivity('download failed (no zip archive)', 0);
            return false;
        }
        return $content;
    }

    private function MaskUrl($url)
    {
        $s = $this->MaskSecrets($url);
        if ($this->GetUnmaskSecretsUntil() > 0) {
            return $s;
        }
        // Zugangsdaten in der URL (https://user:token@host/...)
        return preg_replace('#(://)[^/@\s]+@#', '$1***@', $s);
    }

    private function GetState4FileList()
    {
        $files = $this->ReadFileList();

        $counts = $this->count_state($files);
        if ($counts['lost'] || $counts['missing'] || $counts['moved'] || $counts['renamed'] || $counts['orphan'] || $counts['unknown']) {
            $state = self::$STATE_UNCLEAR;
        } elseif ($counts['modified']) {
            $state = self::$STATE_MODIFIED;
        } elseif ($counts['added'] || $counts['removed'] || $counts['outdated']) {
            $state = self::$STATE_UPDATEABLE;
        } else {
            $state = self::$STATE_SYNCED;
        }

        return $state;
    }

    private function LocalRequestAction($ident, $value)
    {
        $r = true;
        switch ($ident) {
            case 'PerformCheck':
                $this->PerformCheck();
                break;
            case 'SearchMissing':
                $this->SearchMissing();
                break;
            case 'PerformAdjustment':
                $this->PerformAdjustment();
                break;
            case 'ConnectScript':
                $jparams = json_decode($value, true);
                $this->SendDebug(__FUNCTION__, 'ident=' . $ident . ', params=' . print_r($jparams, true), 0);
                $scriptID = $jparams['scriptID'];
                $filename = $jparams['filename'];
                $location = $jparams['location'];
                $adjustLocation = $jparams['adjustLocation'];
                $this->ConnectScript($scriptID, $filename, $location, $adjustLocation);
                break;
            case 'DeleteItem':
                $jparams = json_decode($value, true);
                $this->SendDebug(__FUNCTION__, 'ident=' . $ident . ', params=' . print_r($jparams, true), 0);
                $filename = $jparams['filename'];
                $this->DeleteItem($filename);
                break;
            case 'ReloadForm':
                $this->ReloadForm();
                break;
            case 'Refresh_FileList':
                $values = $this->build_values_FileList();
                $n_values = count($values) > 0 ? min(count($values), 20) : 1;

                $this->UpdateFormField(self::$FILE_LIST, 'values', json_encode($values));
                $this->UpdateFormField(self::$FILE_LIST, 'rowCount', $n_values);

                $files = $this->ReadFileList();
                $counts = $this->count_state($files);
                $cs = [];
                foreach ($this->state_names() as $name) {
                    if (isset($counts[$name]) && $counts[$name] > 0) {
                        $cs[] = $this->state2text($name) . '=' . $counts[$name];
                    }
                }
                $s = count($cs) ? implode(', ', $cs) : 'ok';

                $this->UpdateFormField('TotalState', 'caption', $s);

                $curPath = $this->getSubPath(self::$CUR_DIR);
                $curDict = $this->readDictonary($curPath);
                $curVersion = $curDict['version'] ?? '';
                $curTimestamp = isset($curDict['tstamp']) ? date('d.m.Y H:i:s', (int) $curDict['tstamp']) : '';
                $this->UpdateFormField('CurVersion', 'caption', $curVersion . ' (' . $curTimestamp . ')');

                break;
            case 'UpdateFormField_FileList':
                $jparams = json_decode($value, true);
                $this->SendDebug(__FUNCTION__, 'ident=' . $ident . ', params=' . print_r($jparams, true), 0);
                $id = $jparams['id'] != '' ? (int) substr($jparams['id'], 1) : 0;
                $filename = $jparams['filename'];
                $name = $jparams['name'];
                $location = $jparams['location'];

                $this->UpdateFormField('openObject_FileList', 'objectID', $id);
                $this->UpdateFormField('openObject_FileList', 'visible', $id ? true : false);

                $this->UpdateFormField('connectScript_Popup', 'visible', true);
                $this->UpdateFormField('connectScript_Filename', 'value', $filename);
                $this->UpdateFormField('connectScript_Name', 'value', $name);
                $this->UpdateFormField('connectScript_Location', 'value', $location);
                $this->UpdateFormField('connectScript_ScriptID', 'value', $id);

                $this->UpdateFormField('DeleteItem', 'visible', true);

                $values = [
                    [
                        'title' => $this->Translate('Filename'),
                        'value' => $filename,
                    ],
                    [
                        'title' => $this->Translate('Name'),
                        'value' => $name,
                    ],
                    [
                        'title' => $this->Translate('Location'),
                        'value' => $location,
                    ],
                ];
                $title = $this->Translate('State');
                foreach ($jparams['states'] as $state) {
                    $values[] = [
                        'title' => $title,
                        'value' => $state['name'],
                    ];
                    $title = '';
                    if ($state['info'] != '') {
                        $v = is_array($state['info']) ? implode(', ', $state['info']) : $state['info'];
                        $values[] = [
                            'title' => '',
                            'value' => '(' . $v . ')',
                        ];
                    }
                }
                $n_values = count($values);
                $this->UpdateFormField('ShowItem', 'visible', true);
                $this->UpdateFormField('ShowItem_List', 'values', json_encode($values));
                $this->UpdateFormField('ShowItem_List', 'rowCount', $n_values);

                $diffValues = $this->build_values_Diff($filename, $id);
                $this->UpdateFormField('ShowDiff', 'visible', $diffValues != []);
                if ($diffValues != []) {
                    $this->UpdateFormField('ShowDiff_List', 'values', json_encode($diffValues));
                }
                break;
            case 'CheckSource':
                $this->CheckSource();
                break;
            case 'SelectDifference':
                $jparams = @json_decode($value, true);
                $this->SendDebug(__FUNCTION__, 'ident=' . $ident . ', params=' . print_r($jparams, true), 0);
                $this->SelectDifference(is_array($jparams) ? $jparams : []);
                break;
            case 'DeleteSourceEntry':
                $jparams = @json_decode($value, true);
                $this->SendDebug(__FUNCTION__, 'ident=' . $ident . ', params=' . print_r($jparams, true), 0);
                $this->DeleteSourceEntry(is_array($jparams) ? $jparams : []);
                break;
            case 'SelectCandidate':
                $jparams = @json_decode($value, true);
                $this->SendDebug(__FUNCTION__, 'ident=' . $ident . ', params=' . print_r($jparams, true), 0);
                $this->SelectCandidate(is_array($jparams) ? $jparams : []);
                break;
            case 'MarkCandidate':
                $jparams = @json_decode($value, true);
                $this->SendDebug(__FUNCTION__, 'ident=' . $ident . ', params=' . print_r($jparams, true), 0);
                $this->MarkCandidate((int) ($jparams['id'] ?? 0), (string) ($jparams['filename'] ?? ''), (bool) ($jparams['mark'] ?? false));
                break;
            case 'TransferToRepository':
                $this->TransferToRepository();
                break;
            case 'Save2Media':
                $jparams = json_decode($value, true);
                $this->SendDebug(__FUNCTION__, 'ident=' . $ident . ', params=' . print_r($jparams, true), 0);
                $ident = $jparams['ident'];
                $content = $jparams['content'];
                $this->Save2Media($ident, $content);
                break;
            default:
                $r = false;
                break;
        }
        return $r;
    }

    public function RequestAction($ident, $value)
    {
        if ($this->LocalRequestAction($ident, $value)) {
            return;
        }
        if ($this->CommonRequestAction($ident, $value)) {
            return;
        }

        if ($this->GetStatus() == IS_INACTIVE) {
            $this->SendDebug(__FUNCTION__, $this->GetStatusText() . ' => skip', 0);
            return;
        }

        $this->SendDebug(__FUNCTION__, 'ident=' . $ident . ', value=' . $value, 0);

        $r = false;
        switch ($ident) {
            default:
                $this->SendDebug(__FUNCTION__, 'invalid ident ' . $ident, 0);
                break;
        }
        if ($r) {
            $this->SetValue($ident, $value);
        }
    }

    private function checkDir($path, $autoCreate)
    {
        if (file_exists($path)) {
            if (is_dir($path) == false) {
                $this->SendDebug(__FUNCTION__, $path . ' is not a directory', 0);
                return false;
            }
        } else {
            if ($autoCreate == false) {
                $this->SendDebug(__FUNCTION__, 'missing directory ' . $path, 0);
                return false;
            }
            if (mkdir($path) == false) {
                $this->SendDebug(__FUNCTION__, 'unable to create directory ' . $path, 0);
                return false;
            }
        }
        return true;
    }

    private function changeDir($path)
    {
        if (chdir($path) == false) {
            $this->SendDebug(__FUNCTION__, 'can\'t change to direactory ' . $path, 0);
            return false;
        }
        return true;
    }

    private function makeDir($path)
    {
        if (mkdir($path) == false) {
            $this->SendDebug(__FUNCTION__, 'unable to create directory ' . $path, 0);
            return false;
        }
        return true;
    }

    private function rmDir($path)
    {
        if (is_dir($path)) {
            $files = scandir($path);
            foreach ($files as $file) {
                if ($file === '.' || $file === '..') {
                    continue;
                }
                $_path = $path . '/' . $file;
                if (is_dir($_path)) {
                    if ($this->rmDir($_path) == false) {
                        return false;
                    }
                } else {
                    if (unlink($_path) == false) {
                        $this->SendDebug(__FUNCTION__, 'unable to delete file ' . $_path, 0);
                        return false;
                    }
                }
            }
            if (rmdir($path) == false) {
                $this->SendDebug(__FUNCTION__, 'unable to delete directory ' . $path, 0);
                return false;
            }
        } elseif (unlink($path) == false) {
            $this->SendDebug(__FUNCTION__, 'unable to delete file ' . $path, 0);
            return false;
        }
        return true;
    }

    private function readFile($fname, &$data, &$err)
    {
        $data = '';
        $err = '';

        if (file_exists($fname) == false) {
            $this->SendDebug(__FUNCTION__, 'missing file ' . $fname, 0);
            $err = 'missing file ' . $fname;
            return false;
        }
        $fp = fopen($fname, 'r');
        if ($fp == false) {
            $this->SendDebug(__FUNCTION__, 'unable to open file ' . $fname, 0);
            $err = 'unable to open file ' . $fname;
            return false;
        }
        $n = filesize($fname);
        $data = $n > 0 ? fread($fp, $n) : '';
        if ($data === false) {
            $this->SendDebug(__FUNCTION__, 'unable to read ' . $n . ' bytes from  file ' . $fname, 0);
            $err = 'unable to read ' . $n . ' bytes from file ' . $fname;
            return false;
        }
        if (fclose($fp) == false) {
            $this->SendDebug(__FUNCTION__, 'unable to close file ' . $fname, 0);
            $err = 'unable to close file ' . $fname;
            return false;
        }
        return true;
    }

    private function readDictonary($path)
    {
        $fname = $path . DIRECTORY_SEPARATOR . self::$DICTIONARY_FILE;
        if ($this->readFile($fname, $data, $err) == false) {
            return false;
        }
        $dict = @json_decode((string) $data, true);
        if ($dict == false) {
            $this->SendDebug(__FUNCTION__, 'invalid json (' . json_last_error_msg() . ') in file ' . $fname . ', data=' . $data, 0);
            return false;
        }
        return $dict;
    }

    public function ReadAutoload(string &$err)
    {
        $fname = IPS_GetKernelDir() . 'scripts' . DIRECTORY_SEPARATOR . '__autoload.php';
        if ($this->readFile($fname, $data, $err) == false) {
            if ($err != '') {
                echo $err . PHP_EOL;
            }
        }
        return $data;
    }

    private function writeFile($fname, $data, $overwrite, &$err)
    {
        $err = '';
        if ($overwrite == false && file_exists($fname)) {
            $this->SendDebug(__FUNCTION__, 'file ' . $fname . ' already exists', 0);
            $err = 'file ' . $fname . ' already exists';
            return false;
        }
        $fp = fopen($fname, 'w');
        if ($fp == false) {
            $this->SendDebug(__FUNCTION__, 'unable to create file ' . $fname, 0);
            $err = 'unable to create file ' . $fname;
            return false;
        }
        $n = strlen($data);
        if (fwrite($fp, $data, $n) === false) {
            $this->SendDebug(__FUNCTION__, 'unable to write ' . $n . ' bytes to file ' . $fname, 0);
            $err = 'unable to write ' . $n . ' bytes to file ' . $fname;
            return false;
        }
        if (fclose($fp) == false) {
            $this->SendDebug(__FUNCTION__, 'unable to close file ' . $fname, 0);
            $err = 'unable to close file ' . $fname;
            return false;
        }
        return true;
    }

    public function WriteAutoload(string $data, bool $overwrite, string &$err)
    {
        $fname = IPS_GetKernelDir() . 'scripts' . DIRECTORY_SEPARATOR . '__autoload.php';
        $ret = $this->writeFile($fname, $data, $overwrite, $err);
        if ($err != '') {
            echo $err . PHP_EOL;
        }
        return $ret;
    }

    private function getBasePath()
    {
        $path = $this->ReadPropertyString('path');
        $package_name = $this->ReadPropertyString('package_name');
        return $path . DIRECTORY_SEPARATOR . $package_name;
    }

    private function getSubPath($subPath)
    {
        return $this->getBasePath() . DIRECTORY_SEPARATOR . $subPath;
    }

    private function Location2ParentChain($location, $createParents)
    {
        $objID = 0;
        $parents = [$objID];
        // leere Angabe = Wurzel des Objektbaums; leere Teile (z. B. doppelter Trenner) werden übergangen
        $path = array_filter(explode('\\', (string) $location), function ($part)
        {
            return trim($part) != '';
        });
        foreach ($path as $part) {
            $parID = $objID;
            @$objID = IPS_GetObjectIDByName($part, $parID);
            if ($objID == false) {
                if ($createParents == false) {
                    $parents = [];
                    break;
                }
                $objID = IPS_CreateCategory();
                if ($objID == false) {
                    $this->SendDebug(__FUNCTION__, 'unable to create category', 0);
                    return false;
                }
                IPS_SetName($objID, $part);
                IPS_SetParent($objID, $parID);
            }
            $parents[] = $objID;
        }
        return array_reverse($parents);
    }

    private function CheckFileList(&$msgFileV)
    {
        $basePath = $this->getBasePath();
        $topPath = $this->getSubPath(self::$TOP_DIR);
        $curPath = $this->getSubPath(self::$CUR_DIR);

        $topDict = $this->readDictonary($topPath);
        if ($topDict === false) {
            $this->SendDebug(__FUNCTION__, 'no valid top-dictionary', 0);
            return false;
        }
        $this->SendDebug(__FUNCTION__, 'top-dictionary=' . print_r($topDict, true), 0);

        $curDict = $this->readDictonary($curPath);
        if ($curDict === false) {
            $this->SendDebug(__FUNCTION__, 'no valid cur-dictionary', 0);
            return false;
        }
        $this->SendDebug(__FUNCTION__, 'cur-dictionary=' . print_r($curDict, true), 0);

        $curFiles = $this->ValidateDictionaryFiles($curDict, 'cur');
        $topFiles = $this->ValidateDictionaryFiles($topDict, 'top');

        $oldFiles = $this->ReadFileList();

        $dflt = [
            'filename' => '',
            'name'     => '',
            'location' => '',
            'id'       => 0,
            'requires' => [],
            'added'    => false,
            'removed'  => false,
            'lost'     => false,
            'moved'    => false,
            'orphan'   => false,
            'missing'  => false,
            'modified' => false,
            'renamed'  => false,
            'outdated' => false,
            'unknown'  => false,
        ];

        $updateableFiles = [];
        foreach ($curFiles as $curFile) {
            $topFname = $topPath . DIRECTORY_SEPARATOR . self::$FILE_DIR . DIRECTORY_SEPARATOR . $curFile['filename'];
            $curFname = $curPath . DIRECTORY_SEPARATOR . self::$FILE_DIR . DIRECTORY_SEPARATOR . $curFile['filename'];
            if ($this->readFile($topFname, $topContent, $err) == false) {
                continue;
            }
            if ($this->readFile($curFname, $curContent, $err) == false) {
                continue;
            }
            if (strcmp($curContent, $topContent) != 0) {
                $updateableFiles[] = $curFile['filename'];
            }
        }
        $this->SendDebug(__FUNCTION__, 'updateableFiles=' . print_r($updateableFiles, true), 0);

        $newFiles = [];
        foreach ($curFiles as $curFile) {
            $msgV = $msgFileV[$curFile['filename']]['msgV'] ?? [];

            $fnd = false;
            foreach ($oldFiles as $oldFile) {
                if ($curFile['filename'] == $oldFile['filename']) {
                    $fnd = true;
                    break;
                }
            }
            $newFile = $dflt;
            $newFile['filename'] = $curFile['filename'];
            $newFile['name'] = $curFile['name'];
            $newFile['location'] = $curFile['location'];
            if ($fnd) {
                $msgV[] = 'found in prev';
                $scriptID = $oldFile['id'];
                if ($this->IsValidID($scriptID) == false) {
                    $scriptID = 0;
                } elseif (IPS_ObjectExists($scriptID) == false) {
                    $this->SendDebug(__FUNCTION__, 'script ' . $scriptID . ' disappeared', 0);
                    $this->AddModuleActivity('script ' . $scriptID . ' "' . $newFile['filename'] . '" disappeared', 0);
                    $scriptID = 0;
                }
                $newFile['id'] = $scriptID;
            } else {
                $scriptID = 0;
                $msgV[] = 'new file';
            }

            $fname = $curPath . DIRECTORY_SEPARATOR . self::$FILE_DIR . DIRECTORY_SEPARATOR . $newFile['filename'];
            if ($this->readFile($fname, $curContent, $err) == false) {
                if ($scriptID == 0) {
                    $msgV[] = 'not longer in repository';
                    $msgFileV[$curFile['filename']] = ['file' => $curFile, 'msgV' => $msgV];
                    // $this->SendDebug(__FUNCTION__, '1:'.print_r($msgFileV[$curFile['filename']], true),0);
                    continue;
                }
                $newFile['lost'] = $err;
                $msgV[] = 'not in repository';
            } else {
                if ($scriptID == 0) {
                    $newFile['missing'] = true;
                    $msgV[] = 'script is missing';
                } else {
                    $ipsContent = IPS_GetScriptContent($scriptID);
                    if (strcmp($curContent, $ipsContent) != 0) {
                        $newFile['modified'] = true;
                        $msgV[] = 'script-content is changed';
                    } else {
                        $msgV[] = 'script unchanged';
                    }
                    if (in_array($curFile['filename'], $updateableFiles)) {
                        $newFile['outdated'] = true;
                        $msgV[] = 'script is outdateable';
                    }
                    if (IPS_GetName($scriptID) != $newFile['name']) {
                        $newFile['renamed'] = IPS_GetName($scriptID);
                        $msgV[] = 'script is renamed';
                    } else {
                        $newFile['renamed'] = false;
                    }
                }
            }

            $newFile['requires'] = [];
            foreach ($topFiles as $topFile) {
                if ($topFile['filename'] == $curFile['filename']) {
                    $newFile['requires'] = $topFile['requires'] ?? [];
                    break;
                }
            }

            $newFiles[] = $newFile;

            $msgFileV[$newFile['filename']] = ['file' => $newFile, 'msgV' => $msgV];
            // $this->SendDebug(__FUNCTION__, '2:'.print_r($msgFileV[$newFile['filename']], true),0);
        }
        foreach ($oldFiles as $oldFile) {
            $msgV = $msgFileV[$oldFile['filename']]['msgV'] ?? [];

            if ($oldFile['id'] == 0) {
                continue;
            }

            $fnd = false;
            foreach ($topFiles as $topFile) {
                if ($topFile['filename'] == $oldFile['filename']) {
                    $fnd = true;
                    break;
                }
            }
            if ($fnd) {
                continue;
            }

            // schon übernommen (noch in cur bzw. doppelter Eintrag in der alten Liste) => nur markieren, nicht erneut anhängen
            $idx = false;
            foreach ($newFiles as $i => $f) {
                if ($f['filename'] == $oldFile['filename']) {
                    $idx = $i;
                    break;
                }
            }
            if ($idx !== false) {
                if ($newFiles[$idx]['removed'] == false) {
                    $newFiles[$idx]['removed'] = true;
                    $msgV[] = 'removed in repository';
                    $msgFileV[$oldFile['filename']] = ['file' => $newFiles[$idx], 'msgV' => $msgV];
                }
                continue;
            }

            $newFile = $dflt;
            $newFile['filename'] = $oldFile['filename'];
            $newFile['name'] = $oldFile['name'];
            $newFile['location'] = $oldFile['location'];
            $newFile['id'] = $oldFile['id'];
            $newFile['requires'] = $oldFile['requires'] ?? [];
            $newFile['removed'] = true;
            $newFiles[] = $newFile;

            $msgV[] = 'removed in repository';
            $msgFileV[$newFile['filename']] = ['file' => $newFile, 'msgV' => $msgV];
            // $this->SendDebug(__FUNCTION__, '3:'.print_r($msgFileV[$newFile['filename']], true),0);
        }
        foreach ($topFiles as $topFile) {
            $msgV = $msgFileV[$topFile['filename']]['msgV'] ?? [];

            $fnd = false;
            foreach ($newFiles as $newFile) {
                if ($topFile['filename'] == $newFile['filename']) {
                    $fnd = true;
                    break;
                }
            }
            if ($fnd) {
                continue;
            }

            $newFile = $dflt;
            $newFile['filename'] = $topFile['filename'];
            $newFile['name'] = $topFile['name'];
            $newFile['location'] = $topFile['location'];
            $newFile['requires'] = $topFile['requires'] ?? [];
            $newFile['added'] = true;
            // bereits verknüpft (z. B. auf dem Quellsystem nach der Übernahme ins Repository) => Verknüpfung erhalten
            foreach ($oldFiles as $oldFile) {
                if ($oldFile['filename'] == $topFile['filename'] && $this->IsValidID($oldFile['id']) && IPS_ObjectExists($oldFile['id'])) {
                    $newFile['id'] = $oldFile['id'];
                    break;
                }
            }
            $newFiles[] = $newFile;

            $msgV[] = 'added to repository';
            $msgFileV[$newFile['filename']] = ['file' => $newFile, 'msgV' => $msgV];
            // $this->SendDebug(__FUNCTION__, '4:'.print_r($msgFileV[$newFile['filename']], true),0);
        }
        foreach ($newFiles as $index => $newFile) {
            $msgV = $msgFileV[$newFile['filename']]['msgV'] ?? [];

            $scriptID = $newFile['id'];
            if ($scriptID == 0) {
                continue;
            }

            if (IPS_ObjectExists($scriptID) == false) {
                $newFile['id'] = 0;
                $newFile['missing'] = true;
                $newFiles[$index] = $newFile;

                $msgV[] = 'script is missing';
                $msgFileV[$newFile['filename']] = ['file' => $newFile, 'msgV' => $msgV];
                // $this->SendDebug(__FUNCTION__, '5:'.print_r($msgFileV[$newFile['filename']], true),0);
                continue;
            }

            $parID = IPS_GetParent($scriptID);
            $location = $newFile['location'];
            $parents = $this->Location2ParentChain($location, false);
            if (count($parents) == 0) {
                $newFile['orphan'] = true;
                $newFiles[$index] = $newFile;
                $msgV[] = 'script has no parent';
            } elseif ($parents[0] != $parID) {
                $newFile['moved'] = IPS_GetLocation($scriptID);
                $newFiles[$index] = $newFile;
                $msgV[] = 'script is moved to other location';
            }

            $msgFileV[$newFile['filename']] = ['file' => $newFile, 'msgV' => $msgV];
            // $this->SendDebug(__FUNCTION__, '6:'.print_r($msgFileV[$newFile['filename']], true),0);
        }
        $mapping_function = $this->ReadPropertyString('mapping_function');
        if ($mapping_function != '' && function_exists($mapping_function) == false) {
            $this->SendDebug(__FUNCTION__, 'mapping function "' . $mapping_function . '" not found (missing __autoload.php?)', 0);
            $this->AddModuleActivity('mapping function "' . $mapping_function . '" not found', 0);
            // alle geforderten Schlüsselworte gelten als unbekannt
            foreach ($newFiles as $index => $newFile) {
                if ($newFile['id'] != 0 && $newFile['requires'] != []) {
                    $newFiles[$index]['unknown'] = $newFile['requires'];
                }
            }
            $mapping_function = '';
        }
        if ($mapping_function != '') {
            foreach ($newFiles as $index => $newFile) {
                $msgV = $msgFileV[$newFile['filename']]['msgV'] ?? [];

                $scriptID = $newFile['id'];
                if ($scriptID == 0) {
                    continue;
                }
                $unknown_keywords = [];
                $requires = $newFile['requires'];
                foreach ($requires as $indent) {
                    $r = $mapping_function($indent);
                    if ($r === false) {
                        $unknown_keywords[] = $indent;
                    }
                }
                if ($unknown_keywords != []) {
                    $newFile['unknown'] = $unknown_keywords;
                    $msgV[] = 'unknown keyword(s)=[' . implode(',', $unknown_keywords) . ']';
                } else {
                    $newFile['unknown'] = false;
                }
                $newFiles[$index] = $newFile;

                $msgFileV[$newFile['filename']] = ['file' => $newFile, 'msgV' => $msgV];
                // $this->SendDebug(__FUNCTION__, '7:'.print_r($msgFileV[$newFile['filename']], true),0);
            }
        }

        $this->WriteFileList($newFiles);

        $diff_cmd = $this->getDiffCommand();
        if ($diff_cmd == '') {
            $this->SendDebug(__FUNCTION__, 'no diff command, no patch file', 0);
            return true;
        }

        $chgPath = $this->getSubPath(self::$CHG_DIR);
        if ($this->SyncRepository(self::$CHG_DIR) == false) {
            return false;
        }

        foreach ($newFiles as $index => $newFile) {
            $scriptID = $newFile['id'];
            if ($scriptID == 0) {
                continue;
            }
            if ($newFile['modified'] !== false) {
                $ipsContent = IPS_GetScriptContent($scriptID);
                $fname = $chgPath . DIRECTORY_SEPARATOR . self::$FILE_DIR . DIRECTORY_SEPARATOR . $newFile['filename'];
                if ($this->writeFile($fname, $ipsContent, true, $err) == false) {
                    return false;
                }
            }
        }

        if ($this->changeDir($chgPath) == false) {
            return false;
        }

        if ($this->diffFiles($chgPath, $curPath, $patchContent) == false) {
            return false;
        }
        $this->SetMediaContent(self::$DIFF_TO_CUR, $patchContent);

        if ($this->diffFiles($chgPath, $topPath, $patchContent) == false) {
            return false;
        }
        $this->SetMediaContent(self::$DIFF_TO_TOP, $patchContent);

        if ($this->changeDir($basePath) == false) {
            return false;
        }

        if ($this->rmDir($chgPath) == false) {
            return false;
        }

        return true;
    }

    private function IsValidFilename($filename)
    {
        // nur reine Dateinamen, kein Pfad
        if (is_string($filename) == false || $filename == '' || $filename == '.' || $filename == '..') {
            return false;
        }
        return basename($filename) == $filename && strpos($filename, '\\') === false;
    }

    private function ValidateDictionaryFiles($dict, $what)
    {
        $files = [];
        foreach ((array) ($dict['files'] ?? []) as $file) {
            if (is_array($file) == false) {
                $this->SendDebug(__FUNCTION__, $what . ': invalid entry ' . print_r($file, true), 0);
                continue;
            }
            $filename = $file['filename'] ?? '';
            if ($this->IsValidFilename($filename) == false) {
                $this->SendDebug(__FUNCTION__, $what . ': invalid filename "' . print_r($filename, true) . '" => ignored', 0);
                $this->AddModuleActivity('ignore entry with invalid filename', 0);
                continue;
            }
            $file['name'] = (string) ($file['name'] ?? '');
            $file['location'] = (string) ($file['location'] ?? '');
            $file['requires'] = (array) ($file['requires'] ?? []);
            if ($file['name'] == '') {
                $this->SendDebug(__FUNCTION__, $what . ': missing name for "' . $filename . '" => ignored', 0);
                continue;
            }
            $files[] = $file;
        }
        return $files;
    }

    private function SearchMissing()
    {
        $msgFileV = [];
        $files = $this->ReadFileList();
        foreach ($files as $index => $file) {
            $msgV = $msgFileV[$file['filename']]['msgV'] ?? [];

            if ($file['id'] != 0) {
                continue;
            }

            $location = $file['location'];
            $parents = $this->Location2ParentChain($location, false);
            if (count($parents) == 0) {
                $this->SendDebug(__FUNCTION__, 'unable to resolve location "' . $location . '"', 0);
                $msgV[] = 'unable to resolve location "' . $location . '"';
                $msgFileV[$file['filename']] = ['file' => $file, 'msgV' => $msgV];
                continue;
            }
            $parID = $parents[0];
            $name = $file['name'];
            $scriptID = @IPS_GetObjectIDByName($name, $parID);
            if ($scriptID) {
                $this->SendDebug(__FUNCTION__, 'script ' . $scriptID . ' found by name "' . $name . '"', 0);
                $file['id'] = $scriptID;
                $file['missing'] = false;
                $files[$index] = $file;
                $msgV[] = 'found script by name';
                $this->AddModuleActivity('found existing script ' . $scriptID . ' by name "' . $name . '"', 0);
            } else {
                $msgV[] = 'script with name "' . $name . '" not found';
            }

            $msgFileV[$file['filename']] = ['file' => $file, 'msgV' => $msgV];
        }

        $this->WriteFileList($files);

        foreach ($msgFileV as $msgFile) {
            $this->SendDebug(__FUNCTION__, $this->printFile($msgFile['file']) . ' => ' . implode(', ', $msgFile['msgV']), 0);
        }

        return true;
    }

    private function PerformAdjustment()
    {
        if (IPS_SemaphoreEnter($this->SemaphoreID, self::$semaphoreTM) == false) {
            $this->SendDebug(__FUNCTION__, 'repository is locked', 0);
            return false;
        }

        $content = $this->GetMediaContent(self::$TOP_ARCHIVE);
        if ($content == '') {
            $this->SendDebug(__FUNCTION__, 'no archive of the new version', 0);
            IPS_SemaphoreLeave($this->SemaphoreID);
            return false;
        }
        $this->SetMediaContent(self::$CUR_ARCHIVE, $content);
        if ($this->SyncRepository(self::$CUR_DIR) == false) {
            IPS_SemaphoreLeave($this->SemaphoreID);
            return false;
        }

        $basePath = $this->getBasePath();
        $curPath = $this->getSubPath(self::$CUR_DIR);

        $msgFileV = [];
        $this->CheckFileList($msgFileV);

        $files = $this->ReadFileList();
        foreach ($files as $index => $file) {
            $msgV = $msgFileV[$file['filename']]['msgV'] ?? [];

            $curContent = '';
            if ($file['missing'] !== false || $file['modified'] !== false) {
                $fname = $curPath . DIRECTORY_SEPARATOR . self::$FILE_DIR . DIRECTORY_SEPARATOR . $file['filename'];
                if ($this->readFile($fname, $curContent, $err) == false) {
                    $msgV[] = 'can\'t read file from repository';
                    $msgFileV[$file['filename']] = ['file' => $file, 'msgV' => $msgV];
                    $this->AddModuleActivity('unable to read file "' . $file['filename'] . '"', 0);
                    continue;
                }
            }

            if ($file['missing'] !== false) {
                $scriptID = IPS_CreateScript(SCRIPTTYPE_PHP);
                if ($scriptID == false) {
                    $this->SendDebug(__FUNCTION__, 'unable to create script', 0);
                    $msgV[] = 'unable to set script content';
                    $msgFileV[$file['filename']] = ['file' => $file, 'msgV' => $msgV];
                    $this->AddModuleActivity('failure occured while creating script ' . $scriptID . ' from "' . $file['filename'] . '" (create)', 0);
                    continue;
                }
                if (IPS_SetScriptContent($scriptID, $curContent) == false) {
                    $this->SendDebug(__FUNCTION__, 'unable to set content to script ' . $scriptID, 0);
                    $msgV[] = 'unable to set script content';
                    $msgFileV[$file['filename']] = ['file' => $file, 'msgV' => $msgV];
                    $this->AddModuleActivity('failure occured while creating script ' . $scriptID . ' from "' . $file['filename'] . '" (content)', 0);
                    continue;
                }
                $location = $file['location'];
                $parents = $this->Location2ParentChain($location, true);
                if ($parents === false) {
                    $this->SendDebug(__FUNCTION__, 'unable to resolve location "' . $location . '"', 0);
                    $msgV[] = 'unable to resolve location "' . $location . '"';
                    $msgFileV[$file['filename']] = ['file' => $file, 'msgV' => $msgV];
                    $this->AddModuleActivity('failure occured while creating script ' . $scriptID . ' from "' . $file['filename'] . '" (location)', 0);
                    continue;
                }
                $parID = $parents[0];
                if (IPS_SetParent($scriptID, $parID) == false) {
                    $this->SendDebug(__FUNCTION__, 'unable to set parent ' . $parID . ' to script ' . $scriptID, 0);
                    $msgV[] = 'unable to set parent ' . $parID;
                    $msgFileV[$file['filename']] = ['file' => $file, 'msgV' => $msgV];
                    $this->AddModuleActivity('failure occured while creating script ' . $scriptID . ' from "' . $file['filename'] . '" (parent)', 0);
                    continue;
                }
                $name = $file['name'];
                $nV = [];
                foreach (IPS_GetChildrenIDs($parID) as $cID) {
                    $nV[] = IPS_GetName($cID);
                }
                sort($nV);
                $idx = 0;
                foreach ($nV as $n) {
                    if ($n == $name) {
                        $idx = 1;
                    } elseif (preg_match('/^' . preg_quote($name, '/') . ' \(([0-9]+)\)$/', $n, $r)) {
                        $idx = $r[1];
                    }
                }
                if ($idx > 0) {
                    $msgV[] = 'script with name "' . $name . '" already exists';
                    $msgFileV[$file['filename']] = ['file' => $file, 'msgV' => $msgV];
                    $this->AddModuleActivity('problem while creating script ' . $scriptID . ' from "' . $file['filename'] . '" (duplicate)', 0);
                    $name .= ' (' . ($idx + 1) . ')';
                }
                if (IPS_SetName($scriptID, $name) == false) {
                    $this->SendDebug(__FUNCTION__, 'unable to set name "' . $name . '" to script ' . $scriptID, 0);
                    $msgV[] = 'unable to set script name "' . $name . '"';
                    $msgFileV[$file['filename']] = ['file' => $file, 'msgV' => $msgV];
                    $this->AddModuleActivity('failure occured while creating script ' . $scriptID . ' from "' . $file['filename'] . '" (name)', 0);
                    continue;
                }

                $file['id'] = $scriptID;
                $file['missing'] = false;
                $files[$index] = $file;
                $this->SendDebug(__FUNCTION__, 'create script ' . $scriptID . ', file=' . print_r($file, true), 0);
                $msgV[] = 'create script';
                $msg = 'create script ' . $scriptID . ' from "' . $file['filename'] . '"';
                if ($parID) {
                    $msg .= ' with parent ' . $parID;
                }
                $this->AddModuleActivity($msg, 0);
            }

            if ($file['modified'] !== false) {
                $scriptID = $file['id'];
                if (IPS_SetScriptContent($scriptID, $curContent) == false) {
                    $this->SendDebug(__FUNCTION__, 'unable to set content to script ' . $scriptID, 0);
                    $msgV[] = 'unable to set script content';
                    $msgFileV[$file['filename']] = ['file' => $file, 'msgV' => $msgV];
                    $this->AddModuleActivity('failure occured while creating script ' . $scriptID . ' from "' . $file['filename'] . '" (content)', 0);
                    continue;
                }
                $file['modified'] = false;
                $files[$index] = $file;
                $this->SendDebug(__FUNCTION__, 'update script ' . $scriptID . ', file=' . print_r($file, true), 0);
                $msgV[] = 'update script';
                $this->AddModuleActivity('update script ' . $scriptID . ' from "' . $file['filename'] . '"', 0);
            }

            $scriptID = $file['id'];
            if ($scriptID != 0) {
                $this->SetObjectInfo($scriptID, $file['filename'], $file['location'], $file['name']);
            }

            $msgFileV[$file['filename']] = ['file' => $file, 'msgV' => $msgV];
        }

        foreach ($msgFileV as $msgFile) {
            $this->SendDebug(__FUNCTION__, $this->printFile($msgFile['file']) . ' => ' . implode(', ', $msgFile['msgV']), 0);
        }

        $this->WriteFileList($files);

        $state = $this->GetState4FileList();
        $this->SetValue('State', $state);

        IPS_SemaphoreLeave($this->SemaphoreID);

        return true;
    }

    private function SetObjectInfo($scriptID, $filename, $location, $name)
    {
        if ($this->IsValidID($scriptID) == false) {
            $this->SendDebug(__FUNCTION__, 'ID ' . $scriptID . ' is invalid', 0);
            return false;
        }
        if (IPS_ObjectExists($scriptID) == false) {
            $this->SendDebug(__FUNCTION__, 'no object with ID ' . $scriptID, 0);
            return false;
        }

        $package_name = $this->ReadPropertyString('package_name');

        $keywords = [
            'Source',
            'Source file',
            'Target location',
            'Designation',
        ];

        $new_lines = [];
        $new_lines = [
            $this->Translate('Source') . ': ' . $package_name,
            $this->Translate('Source file') . ': ' . $filename,
            $this->Translate('Target location') . ': ' . $location,
            $this->Translate('Designation') . ': ' . $name,
        ];
        $new_lines[] = '';

        $obj = IPS_GetObject($scriptID);
        $info = $obj['ObjectInfo'];
        $lines = explode(PHP_EOL, $info);
        foreach ($lines as $line) {
            foreach ($keywords as $keyword) {
                if (preg_match('/^' . preg_quote($this->Translate($keyword), '/') . ': /', $line)) {
                    $line = '';
                    break;
                }
            }
            if ($line != '') {
                $new_lines[] = $line;
            }
        }

        $info = implode(PHP_EOL, $new_lines);
        if (IPS_SetInfo($scriptID, $info) == false) {
            $this->SendDebug(__FUNCTION__, 'unable to set info "' . $info . '" to object with ID ' . $scriptID, 0);
            return false;
        }

        return true;
    }

    // ---------------------------------------------------------------------------------------------
    // Quellsystem: Pflege des lokalen Clones des Repositories

    private function getRepositoryPath()
    {
        // vor dem Neuladen des Moduls gibt es die Eigenschaft noch nicht
        $path = rtrim((string) @$this->ReadPropertyString('repository_path'), DIRECTORY_SEPARATOR);
        return $path;
    }

    private function IsSourceSystem()
    {
        return $this->getRepositoryPath() != '';
    }

    private function CheckRepositoryPath(&$err)
    {
        $err = '';
        $repoPath = $this->getRepositoryPath();
        if ($repoPath == '') {
            $err = 'no repository path';
            return false;
        }
        $realRepo = realpath($repoPath);
        if ($realRepo === false || is_dir($realRepo) == false) {
            $err = 'repository path "' . $repoPath . '" does not exist';
            return false;
        }
        // nicht mit den Arbeitsverzeichnissen des Moduls verwechseln (werden beim Entpacken gelöscht)
        foreach ([self::$TOP_DIR, self::$CUR_DIR, self::$CHG_DIR, 'export'] as $sub) {
            $p = realpath($this->getSubPath($sub));
            if ($p !== false && ($realRepo == $p || strpos($realRepo . DIRECTORY_SEPARATOR, $p . DIRECTORY_SEPARATOR) === 0)) {
                $err = 'repository path must not be inside the working directory "' . $sub . '"';
                return false;
            }
        }
        if (file_exists($realRepo . DIRECTORY_SEPARATOR . self::$DICTIONARY_FILE) == false) {
            $err = 'missing ' . self::$DICTIONARY_FILE . ' in repository path';
            return false;
        }
        if (is_dir($realRepo . DIRECTORY_SEPARATOR . self::$FILE_DIR) == false) {
            $err = 'missing directory "' . self::$FILE_DIR . '" in repository path';
            return false;
        }
        return true;
    }

    private function GetLocation4Object($objID)
    {
        // Position im Objektbaum = Ort der übergeordneten Kategorie (Format wie in der dictionary.json)
        $parID = IPS_GetParent($objID);
        return $parID == 0 ? '' : IPS_GetLocation($parID);
    }

    private function DetermineRequires($content)
    {
        $requires = [];
        $mapping_function = $this->ReadPropertyString('mapping_function');
        if ($mapping_function == '') {
            return $requires;
        }
        $pattern = '/\b' . preg_quote($mapping_function, '/') . '\s*\(\s*([\'"])(.*?)\1\s*\)/u';
        if (preg_match_all($pattern, (string) $content, $matches)) {
            foreach ($matches[2] as $ident) {
                if (in_array($ident, $requires) == false) {
                    $requires[] = $ident;
                }
            }
        }
        return $requires;
    }

    private function SameRequires($a, $b)
    {
        $a = array_values(array_unique((array) $a));
        $b = array_values(array_unique((array) $b));
        sort($a);
        sort($b);
        return $a == $b;
    }

    private function SuggestFilename($name, $relPath, $usedFilenames)
    {
        $slug = function ($s)
        {
            $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss']);
            $s = preg_replace('/[^A-Za-z0-9]+/', '-', $s);
            return trim($s, '-');
        };

        $base = $slug($name);
        if ($base == '') {
            $base = 'script';
        }
        $candidates = [$base];
        if ($relPath != '') {
            $p = $slug(str_replace('\\', ' ', $relPath));
            if ($p != '') {
                $candidates[] = $p . '_' . $base;
            }
        }
        // eindeutig auch ohne Unterscheidung von Groß-/Kleinschreibung
        $used = array_map('strtolower', $usedFilenames);
        foreach ($candidates as $c) {
            if (in_array(strtolower($c . '.php'), $used) == false) {
                return $c . '.php';
            }
        }
        $c = end($candidates);
        for ($i = 2; ; $i++) {
            if (in_array(strtolower($c . '-' . $i . '.php'), $used) == false) {
                return $c . '-' . $i . '.php';
            }
        }
    }

    private function GetSourceCategories()
    {
        $catIDs = [];
        $list = @json_decode((string) @$this->ReadPropertyString('source_categories'), true);
        foreach ((array) $list as $entry) {
            $catID = (int) ($entry['categoryID'] ?? 0);
            if ($catID > 0 && IPS_ObjectExists($catID)) {
                $catIDs[] = $catID;
            }
        }
        return $catIDs;
    }

    private function GetExcludedObjects()
    {
        $objIDs = [];
        $list = @json_decode((string) @$this->ReadPropertyString('excluded_objects'), true);
        foreach ((array) $list as $entry) {
            $objID = (int) ($entry['objectID'] ?? 0);
            if ($objID > 0) {
                $objIDs[] = $objID;
            }
        }
        return $objIDs;
    }

    private function IsExcluded($objID, $excludedIDs)
    {
        // das Objekt selbst oder eine übergeordnete Kategorie ist ausgeschlossen
        while ($objID > 0) {
            if (in_array($objID, $excludedIDs)) {
                return true;
            }
            $objID = IPS_GetParent($objID);
        }
        return false;
    }

    private function CollectSourceState()
    {
        $repoPath = $this->getRepositoryPath();
        $dict = $this->readDictonary($repoPath);
        if ($dict === false) {
            $dict = ['files' => []];
        }
        $dictFiles = $this->ValidateDictionaryFiles($dict, 'repository');

        $usedFilenames = [];
        foreach ($dictFiles as $dictFile) {
            $usedFilenames[] = $dictFile['filename'];
        }

        $linkedIDs = [];
        $linkedByFilename = [];
        $unknownLinks = [];
        foreach ($this->ReadFileList() as $file) {
            $scriptID = (int) ($file['id'] ?? 0);
            if ($this->IsValidID($scriptID) && IPS_ScriptExists($scriptID)) {
                if (in_array($file['filename'], $usedFilenames)) {
                    $linkedByFilename[$file['filename']] = $scriptID;
                    $linkedIDs[] = $scriptID;
                } else {
                    // verknüpft, aber nicht (mehr) in der dictionary.json des Repositorys
                    $unknownLinks[] = $file;
                }
            }
        }

        $pending = @json_decode((string) $this->GetBuffer('SourcePending'), true);
        if (is_array($pending) == false) {
            $pending = [];
        }

        $entries = [];
        foreach ($dictFiles as $dictFile) {
            $filename = $dictFile['filename'];
            $entry = [
                'filename' => $filename,
                'name'     => $dictFile['name'],
                'location' => $dictFile['location'],
                'requires' => $dictFile['requires'],
                'id'       => 0,
                'states'   => [],
            ];
            if (isset($linkedByFilename[$filename]) == false) {
                // im Repository umbenannte Datei: verknüpfter Eintrag mit gleichem Dateinamen (ohne Groß-/Kleinschreibung) bzw. gleichem Namen und Ort
                $renamed = false;
                foreach ($unknownLinks as $idx => $file) {
                    if (strcasecmp($file['filename'], $filename) == 0) {
                        $renamed = $idx;
                        break;
                    }
                }
                if ($renamed === false) {
                    foreach ($unknownLinks as $idx => $file) {
                        if ($file['name'] == $dictFile['name'] && $file['location'] == $dictFile['location']) {
                            $renamed = $idx;
                            break;
                        }
                    }
                }
                if ($renamed === false) {
                    $entry['states'][] = 'not linked';
                    $entries[] = $entry;
                    continue;
                }
                $entry['states'][] = 'filename changed';
                $entry['old_filename'] = $unknownLinks[$renamed]['filename'];
                $linkedByFilename[$filename] = (int) $unknownLinks[$renamed]['id'];
                $linkedIDs[] = (int) $unknownLinks[$renamed]['id'];
                unset($unknownLinks[$renamed]);
            }
            $scriptID = $linkedByFilename[$filename];
            $entry['id'] = $scriptID;

            $content = IPS_GetScriptContent($scriptID);
            $fname = $repoPath . DIRECTORY_SEPARATOR . self::$FILE_DIR . DIRECTORY_SEPARATOR . $filename;
            if ($this->readFile($fname, $repoContent, $err) == false) {
                $entry['states'][] = 'file missing';
            } elseif (strcmp($content, $repoContent) != 0) {
                $entry['states'][] = 'content changed';
            }
            $name = IPS_GetName($scriptID);
            if ($name != $dictFile['name']) {
                $entry['states'][] = 'name changed';
                $entry['new_name'] = $name;
            }
            $location = $this->GetLocation4Object($scriptID);
            if ($location != $dictFile['location']) {
                $entry['states'][] = 'location changed';
                $entry['new_location'] = $location;
            }
            $requires = $this->DetermineRequires($content);
            if ($this->SameRequires($requires, $dictFile['requires']) == false) {
                $entry['states'][] = 'requires changed';
                $entry['new_requires'] = $requires;
            }
            $entries[] = $entry;
        }

        foreach ($unknownLinks as $file) {
            $entries[] = [
                'filename'   => $file['filename'],
                'name'       => $file['name'],
                'location'   => $file['location'],
                'requires'   => $file['requires'] ?? [],
                'id'         => $file['id'],
                'states'     => ['not in repository'],
                'unknown'    => true,
            ];
        }

        $candidates = [];
        $excludedIDs = $this->GetExcludedObjects();
        foreach ($this->GetSourceCategories() as $catID) {
            $objIDs = [];
            $this->GetAllChildenIDs($catID, $objIDs);
            foreach ($objIDs as $objID) {
                if (IPS_ScriptExists($objID) == false || in_array($objID, $linkedIDs)) {
                    continue;
                }
                $script = IPS_GetScript($objID);
                if ($script['ScriptType'] != SCRIPTTYPE_PHP) {
                    continue;
                }
                if ($this->IsExcluded($objID, $excludedIDs)) {
                    continue;
                }
                $fnd = false;
                foreach ($candidates as $c) {
                    if ($c['id'] == $objID) {
                        $fnd = true;
                        break;
                    }
                }
                if ($fnd) {
                    continue;
                }
                $location = $this->GetLocation4Object($objID);
                $catLocation = IPS_GetLocation($catID);
                $relPath = $location == $catLocation ? '' : substr($location, strlen($catLocation) + 1);
                $name = IPS_GetName($objID);
                if (isset($pending[$objID])) {
                    $filename = $pending[$objID];
                } else {
                    $filename = $this->SuggestFilename($name, $relPath, array_merge($usedFilenames, array_values($pending)));
                }
                $usedFilenames[] = $filename;
                $candidates[] = [
                    'id'       => $objID,
                    'name'     => $name,
                    'location' => $location,
                    'filename' => $filename,
                    'pending'  => isset($pending[$objID]),
                ];
            }
        }

        return [
            'dict'       => $dict,
            'entries'    => $entries,
            'candidates' => $candidates,
            'pending'    => $pending,
        ];
    }

    private function build_values_Source($state)
    {
        $values = [];
        foreach ($state['entries'] as $entry) {
            if ($entry['states'] == []) {
                continue;
            }
            $states = [];
            foreach ($entry['states'] as $s) {
                $states[] = $this->Translate($s);
            }
            $info = [];
            if (isset($entry['old_filename'])) {
                $info[] = $this->Translate('previous filename') . ': ' . $entry['old_filename'];
            }
            if (isset($entry['new_name'])) {
                $info[] = $this->Translate('Name') . ': ' . $entry['new_name'];
            }
            if (isset($entry['new_location'])) {
                $info[] = $this->Translate('Location') . ': ' . $entry['new_location'];
            }
            if (isset($entry['new_requires'])) {
                $info[] = 'requires: ' . implode(', ', $entry['new_requires']);
            }
            $values[] = [
                'path'     => $entry['location'] . '\\' . $entry['name'],
                'filename' => $entry['filename'],
                'id'       => $entry['id'] ? ('#' . $entry['id']) : '',
                'state'    => implode(', ', $states),
                'info'     => implode('; ', $info),
                'unknown'  => $entry['unknown'] ?? false,
                'pending'  => false,
                'objid'    => $entry['id'],
            ];
        }
        // vorgemerkte Skripte gehören zu den Änderungen, die übernommen werden
        foreach ($state['candidates'] as $c) {
            if ($c['pending'] == false) {
                continue;
            }
            $values[] = [
                'path'     => ($c['location'] != '' ? $c['location'] . '\\' : '') . $c['name'],
                'filename' => $c['filename'],
                'id'       => '#' . $c['id'],
                'state'    => $this->Translate('marked for adding'),
                'info'     => '',
                'unknown'  => false,
                'pending'  => true,
                'objid'    => $c['id'],
            ];
        }
        return $values;
    }

    private function build_values_Candidates($state)
    {
        $values = [];
        foreach ($state['candidates'] as $c) {
            if ($c['pending']) {
                continue;
            }
            $values[] = [
                'path'     => ($c['location'] != '' ? $c['location'] . '\\' : '') . $c['name'],
                'filename' => $c['filename'],
                'id'       => '#' . $c['id'],
                'state'    => $this->Translate('new'),
                'objid'    => $c['id'],
            ];
        }
        return $values;
    }

    private function SelectDifference(array $row)
    {
        // löschbar ist nur ein Eintrag der Liste der Skripte, der nicht (mehr) im Repository steht
        $this->UpdateFormField('SourceDifferences_Delete', 'visible', (bool) ($row['unknown'] ?? false));
        $this->UpdateFormField('SourceDifferences_Unmark', 'visible', (bool) ($row['pending'] ?? false));
    }

    private function DeleteSourceEntry(array $row)
    {
        $filename = (string) ($row['filename'] ?? '');
        if (($row['unknown'] ?? false) == false || $filename == '') {
            $this->SendDebug(__FUNCTION__, 'entry "' . $filename . '" is not deletable', 0);
            return false;
        }
        $this->AddModuleActivity('delete entry "' . $filename . '" (not in repository)', 0);
        $this->DeleteItem($filename);
        $this->CheckSource();
        return true;
    }

    private function SelectCandidate(array $row)
    {
        $objID = (int) ($row['objid'] ?? 0);
        $ok = $this->IsValidID($objID) && IPS_ScriptExists($objID);
        $this->UpdateFormField('Candidate_Popup', 'visible', $ok);
        $this->UpdateFormField('Candidate_ID', 'value', $ok ? $objID : 0);
        $this->UpdateFormField('Candidate_Path', 'value', $ok ? ('#' . $objID . ' ' . (string) ($row['path'] ?? '')) : '');
        $this->UpdateFormField('Candidate_Filename', 'value', $ok ? (string) ($row['filename'] ?? '') : '');
    }

    private function CheckSource()
    {
        if ($this->CheckRepositoryPath($err) == false) {
            $this->SendDebug(__FUNCTION__, $err, 0);
            $this->PopupMessage($this->Translate('Repository') . ': ' . $err);
            return false;
        }
        $state = $this->CollectSourceState();

        $n_changed = 0;
        foreach ($state['entries'] as $entry) {
            if ($entry['states'] != []) {
                $this->SendDebug(__FUNCTION__, 'filename=' . $entry['filename'] . ', scriptID=' . $entry['id'] . ', states=' . implode(',', $entry['states']), 0);
                $n_changed++;
            }
        }
        foreach ($state['candidates'] as $c) {
            $this->SendDebug(__FUNCTION__, 'candidate ' . $c['id'] . ' "' . $c['location'] . '\\' . $c['name'] . '" => ' . $c['filename'] . ($c['pending'] ? ' (pending)' : ''), 0);
        }
        $this->SendDebug(__FUNCTION__, 'differences=' . $n_changed . ', candidates=' . count($state['candidates']), 0);

        $values = $this->build_values_Source($state);
        $this->UpdateFormField('SourceDifferences', 'values', json_encode($values));
        $this->UpdateFormField('SourceDifferences', 'rowCount', max(1, min(count($values), 20)));
        $values = $this->build_values_Candidates($state);
        $this->UpdateFormField('SourceCandidates', 'values', json_encode($values));
        $this->UpdateFormField('SourceCandidates', 'rowCount', max(1, min(count($values), 20)));
        // nach dem Neuaufbau der Listen ist keine Zeile mehr ausgewählt
        $this->SelectDifference([]);
        $this->SelectCandidate([]);
        return true;
    }

    private function MarkCandidate(int $objID, string $filename, bool $mark)
    {
        $pending = @json_decode((string) $this->GetBuffer('SourcePending'), true);
        if (is_array($pending) == false) {
            $pending = [];
        }
        $state = $this->CollectSourceState();
        $candidate = false;
        foreach ($state['candidates'] as $c) {
            if ($c['id'] == $objID) {
                $candidate = $c;
                break;
            }
        }
        if ($candidate === false) {
            $this->SendDebug(__FUNCTION__, 'object ' . $objID . ' is no candidate', 0);
            return false;
        }
        if ($mark) {
            $filename = trim($filename);
            if ($filename == '') {
                $filename = $candidate['filename'];
            }
            if (substr($filename, -4) != '.php') {
                $filename .= '.php';
            }
            if ($this->IsValidFilename($filename) == false) {
                $this->PopupMessage($this->TranslateFormat('Invalid filename "{$filename}"', ['{$filename}' => $filename]));
                return false;
            }
            foreach ($state['entries'] as $entry) {
                if (strcasecmp($entry['filename'], $filename) == 0) {
                    $this->PopupMessage($this->TranslateFormat('Filename "{$filename}" is already in use', ['{$filename}' => $filename]));
                    return false;
                }
            }
            foreach ($pending as $id => $fn) {
                if ($id != $objID && strcasecmp($fn, $filename) == 0) {
                    $this->PopupMessage($this->TranslateFormat('Filename "{$filename}" is already in use', ['{$filename}' => $filename]));
                    return false;
                }
            }
            $pending[$objID] = $filename;
        } else {
            unset($pending[$objID]);
        }
        $this->SetBuffer('SourcePending', json_encode($pending));
        $this->SendDebug(__FUNCTION__, 'pending=' . print_r($pending, true), 0);
        $this->CheckSource();
        return true;
    }

    private function TransferToRepository()
    {
        if ($this->CheckRepositoryPath($err) == false) {
            $this->SendDebug(__FUNCTION__, $err, 0);
            $this->PopupMessage($this->Translate('Repository') . ': ' . $err);
            return false;
        }
        if (IPS_SemaphoreEnter($this->SemaphoreID, self::$semaphoreTM) == false) {
            $this->SendDebug(__FUNCTION__, 'repository is locked', 0);
            return false;
        }

        $repoPath = $this->getRepositoryPath();
        $filePath = $repoPath . DIRECTORY_SEPARATOR . self::$FILE_DIR;
        $state = $this->CollectSourceState();
        $dict = $state['dict'];

        $msgs = [];
        $changed = false;
        $newDictFiles = [];
        $fileList = $this->ReadFileList();
        foreach ($state['entries'] as $entry) {
            if ($entry['unknown'] ?? false) {
                $msgs[] = $entry['filename'] . ': ' . $this->Translate('not in repository') . ' – ' . $this->Translate('ignored');
                continue;
            }
            $dictFile = [
                'filename' => $entry['filename'],
                'location' => $entry['new_location'] ?? $entry['location'],
                'name'     => $entry['new_name'] ?? $entry['name'],
                'requires' => $entry['new_requires'] ?? $entry['requires'],
            ];
            if ($entry['id'] != 0 && (in_array('content changed', $entry['states']) || in_array('file missing', $entry['states']))) {
                $content = IPS_GetScriptContent($entry['id']);
                if ($this->writeFile($filePath . DIRECTORY_SEPARATOR . $entry['filename'], $content, true, $err) == false) {
                    IPS_SemaphoreLeave($this->SemaphoreID);
                    $this->PopupMessage($err);
                    return false;
                }
                $msgs[] = $entry['filename'] . ': ' . $this->Translate('content');
                $changed = true;
            }
            if (isset($entry['old_filename'])) {
                // Verknüpfung auf den neuen Dateinamen umstellen
                foreach ($fileList as $idx => $file) {
                    if ($file['filename'] == $entry['old_filename'] && (int) $file['id'] == $entry['id']) {
                        $fileList[$idx]['filename'] = $entry['filename'];
                    }
                }
                $msgs[] = $entry['filename'] . ': ' . $this->Translate('previous filename') . ' ' . $entry['old_filename'];
                $this->AddModuleActivity('relink script ' . $entry['id'] . ' from "' . $entry['old_filename'] . '" to "' . $entry['filename'] . '"', 0);
                $changed = true;
            }
            foreach (['name changed' => 'Name', 'location changed' => 'Location', 'requires changed' => 'requires'] as $s => $t) {
                if (in_array($s, $entry['states'])) {
                    $msgs[] = $entry['filename'] . ': ' . $this->Translate($t);
                    $changed = true;
                }
            }
            $newDictFiles[] = $dictFile;
        }

        foreach ($state['candidates'] as $c) {
            if ($c['pending'] == false) {
                continue;
            }
            $content = IPS_GetScriptContent($c['id']);
            if ($this->writeFile($filePath . DIRECTORY_SEPARATOR . $c['filename'], $content, true, $err) == false) {
                IPS_SemaphoreLeave($this->SemaphoreID);
                $this->PopupMessage($err);
                return false;
            }
            $requires = $this->DetermineRequires($content);
            $newDictFiles[] = [
                'filename' => $c['filename'],
                'location' => $c['location'],
                'name'     => $c['name'],
                'requires' => $requires,
            ];
            $fileList[] = $this->NewFileListEntry($c['filename'], $c['name'], $c['location'], $c['id'], $requires);
            $msgs[] = $c['filename'] . ': ' . $this->Translate('added');
            $this->AddModuleActivity('add script ' . $c['id'] . ' as "' . $c['filename'] . '" to repository', 0);
            $changed = true;
        }

        if ($changed == false) {
            IPS_SemaphoreLeave($this->SemaphoreID);
            $this->PopupMessage($this->Translate('Repository is up to date, nothing to transfer'));
            return true;
        }

        // nicht geprüfte Einträge (z. B. ungültige) bleiben unverändert erhalten
        foreach ((array) ($dict['files'] ?? []) as $f) {
            $fnd = false;
            foreach ($newDictFiles as $n) {
                if (is_array($f) && ($f['filename'] ?? '') == $n['filename']) {
                    $fnd = true;
                    break;
                }
            }
            if ($fnd == false) {
                $newDictFiles[] = $f;
            }
        }

        $dict['version'] = (int) ($dict['version'] ?? 0) + 1;
        $dict['tstamp'] = time();
        $dict['files'] = $newDictFiles;
        $newDict = ['version' => $dict['version'], 'tstamp' => $dict['tstamp'], 'files' => $dict['files']];
        foreach ($dict as $k => $v) {
            if (isset($newDict[$k]) == false) {
                $newDict[$k] = $v;
            }
        }
        $data = json_encode($newDict, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        if ($this->writeFile($repoPath . DIRECTORY_SEPARATOR . self::$DICTIONARY_FILE, $data, true, $err) == false) {
            IPS_SemaphoreLeave($this->SemaphoreID);
            $this->PopupMessage($err);
            return false;
        }

        $this->WriteFileList($fileList);
        $this->SetBuffer('SourcePending', '');

        IPS_SemaphoreLeave($this->SemaphoreID);

        foreach ($msgs as $m) {
            $this->SendDebug(__FUNCTION__, $m, 0);
        }
        $this->AddModuleActivity('transfer to repository, version=' . $dict['version'] . ', changes=' . count($msgs), 0);

        $this->CheckSource();
        $msg = $this->TranslateFormat('Repository updated to version {$version}', ['{$version}' => $dict['version']]) . PHP_EOL . PHP_EOL
            . implode(PHP_EOL, $msgs) . PHP_EOL . PHP_EOL
            . $this->Translate('Commit and push the changes in the repository manually');
        $this->PopupMessage($msg);
        return true;
    }

    private function NewFileListEntry($filename, $name, $location, $id, $requires)
    {
        return [
            'filename' => $filename,
            'name'     => $name,
            'location' => $location,
            'id'       => $id,
            'requires' => $requires,
            'added'    => false,
            'removed'  => false,
            'lost'     => false,
            'moved'    => false,
            'orphan'   => false,
            'missing'  => false,
            'modified' => false,
            'renamed'  => false,
            'outdated' => false,
            'unknown'  => false,
        ];
    }

    private function ReadFileList()
    {
        $s = $this->GetMediaContent(self::$FILE_LIST);
        $files = @json_decode((string) $s, true);
        if ($files == false) {
            $files = [];
        }
        return $files;
    }

    private function cmp_fileList($a, $b)
    {
        $a_fullname = $a['location'] . '\\' . $a['name'];
        $b_fullname = $b['location'] . '\\' . $b['name'];
        if ($a_fullname != $b_fullname) {
            return (strcmp($a_fullname, $b_fullname) < 0) ? -1 : 1;
        }

        if ($a['filename'] != $b['filename']) {
            return (strcmp($a['filename'], $b['filename']) < 0) ? -1 : 1;
        }

        return ($a['id'] < $b['id']) ? -1 : 1;
    }

    private function WriteFileList($files)
    {
        usort($files, [__CLASS__, 'cmp_fileList']);
        $s = json_encode($files, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($this->GetMediaContent(self::$FILE_LIST) != $s) {
            $this->SetMediaContent(self::$FILE_LIST, $s);
        }

        $this->SetReferences();
    }

    private function GetAllChildenIDs($objID, &$objIDs)
    {
        $cIDs = IPS_GetChildrenIDs($objID);
        if ($cIDs != []) {
            $objIDs = array_merge($objIDs, $cIDs);
            foreach ($cIDs as $cID) {
                $this->GetAllChildenIDs($cID, $objIDs);
            }
        }
    }

    public function BuildExport(array $objIDs, bool $with_childs)
    {
        $expPath = $this->getSubPath('export');
        $filePath = $expPath . DIRECTORY_SEPARATOR . self::$FILE_DIR;

        if (file_exists($expPath)) {
            if ($this->rmDir($expPath) == false) {
                return false;
            }
        }

        if ($this->makeDir($expPath) == false) {
            return false;
        }
        if ($this->makeDir($filePath) == false) {
            return false;
        }

        $_objIDs = [];
        foreach ($objIDs as $objID) {
            $_objIDs[] = $objID;
            if ($with_childs) {
                $this->GetAllChildenIDs($objID, $_objIDs);
            }
        }

        $files = [];
        foreach ($_objIDs as $objID) {
            $obj = IPS_GetObject($objID);
            if ($obj['ObjectType'] != OBJECTTYPE_SCRIPT) {
                continue;
            }
            $script = IPS_GetScript($objID);
            if ($script['ScriptType'] != SCRIPTTYPE_PHP) {
                continue;
            }
            $name = $obj['ObjectName'];
            $location = IPS_GetLocation($objID);
            $n = strrpos($location, '\\');
            $location = substr($location, 0, $n);
            $filename = str_replace(['.', ' ', DIRECTORY_SEPARATOR, ':'], '-', $name) . '.php';
            $filename = strtr($filename, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss']);
            $files[] = [
                'filename' => $filename,
                'location' => $location,
                'name'     => $name,
            ];
            $fname = $filePath . DIRECTORY_SEPARATOR . $filename;
            $content = IPS_GetScriptContent($objID);
            if ($this->writeFile($fname, $content, true, $err) == false) {
                return false;
            }
        }

        $dict = [
            'version' => 0,
            'tstamp'  => time(),
            'files'   => $files,
        ];

        $fname = $expPath . DIRECTORY_SEPARATOR . self::$DICTIONARY_FILE;
        $data = json_encode($dict, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($this->writeFile($fname, $data, true, $err) == false) {
            return false;
        }
        return true;
    }

    private function count_state($files)
    {
        $counts = [
            'added'     => 0,
            'removed'   => 0,
            'lost'      => 0,
            'moved'     => 0,
            'orphan'    => 0,
            'missing'   => 0,
            'modified'  => 0,
            'renamed'   => 0,
            'outdated'  => 0,
            'unknown'   => 0,
        ];

        foreach ($files as $file) {
            if ($file['added'] !== false) {
                $counts['added']++;
            }
            if ($file['removed'] !== false) {
                $counts['removed']++;
            }
            if ($file['lost'] !== false) {
                $counts['lost']++;
            }
            if ($file['moved'] !== false) {
                $counts['moved']++;
            }
            if ($file['orphan'] !== false) {
                $counts['orphan']++;
            }
            if ($file['missing'] !== false) {
                $counts['missing']++;
            }
            if ($file['modified'] !== false) {
                $counts['modified']++;
            }
            if ($file['renamed'] !== false) {
                $counts['renamed']++;
            }
            if ($file['outdated'] !== false) {
                $counts['outdated']++;
            }
            if ($file['unknown'] !== false) {
                $counts['unknown']++;
            }
        }
        return $counts;
    }

    private function printFile($file)
    {
        $state = [];
        foreach ($this->state_names() as $name) {
            if (isset($file[$name]) && $file[$name] !== false) {
                $state[] = $name;
            }
        }
        if ($state == []) {
            $state[] = 'ok';
        }

        $s = 'filename=' . $file['filename'] . ', scriptID=' . $file['id'] . ', states=' . implode(',', $state);
        return $s;
    }

    private function Save2Media($ident, $content)
    {
        if ($content == '') {
            $this->SendDebug(__FUNCTION__, 'no content -> ignore', 0);
            return true;
        }
        $this->SetMediaContent($ident, base64_decode($content));
        return true;
    }

    // Unterschiede einer Datei: installierte Version → Skript (lokal geändert), installierte → neueste Version (aktualisierbar)
    private function build_values_Diff($filename, $scriptID)
    {
        $file = false;
        foreach ($this->ReadFileList() as $f) {
            if ($f['filename'] == $filename) {
                $file = $f;
                break;
            }
        }
        if ($file === false || $this->IsValidFilename($filename) == false) {
            return [];
        }
        $curFname = $this->getSubPath(self::$CUR_DIR) . DIRECTORY_SEPARATOR . self::$FILE_DIR . DIRECTORY_SEPARATOR . $filename;
        $topFname = $this->getSubPath(self::$TOP_DIR) . DIRECTORY_SEPARATOR . self::$FILE_DIR . DIRECTORY_SEPARATOR . $filename;

        $sections = [];
        if ($file['modified'] !== false && $scriptID > 0 && IPS_ScriptExists($scriptID) && file_exists($curFname)) {
            $tmp = tempnam(sys_get_temp_dir(), 'sd');
            file_put_contents($tmp, IPS_GetScriptContent($scriptID));
            $sections[] = [
                'title' => $this->Translate('locally modified (installed version → script)'),
                'lines' => $this->diffFile($curFname, $tmp, 'installed', 'script #' . $scriptID),
            ];
            unlink($tmp);
        }
        if ($file['outdated'] !== false && file_exists($curFname) && file_exists($topFname)) {
            $sections[] = [
                'title' => $this->Translate('updateable (installed version → newest version)'),
                'lines' => $this->diffFile($curFname, $topFname, 'installed', 'newest'),
            ];
        }

        $maxLines = 2000;
        $values = [];
        foreach ($sections as $section) {
            $values[] = [
                'line'     => '=== ' . $section['title'] . ' ===',
                'rowColor' => '#B0BEC5',
            ];
            if ($section['lines'] === false) {
                $values[] = ['line' => $this->Translate('diff not available')];
                continue;
            }
            foreach ($section['lines'] as $line) {
                if (count($values) >= $maxLines) {
                    $values[] = ['line' => '… ' . $this->Translate('truncated')];
                    break 2;
                }
                $c = substr($line, 0, 1);
                $color = '';
                if (substr($line, 0, 3) == '+++' || substr($line, 0, 3) == '---') {
                    $color = '#CFD8DC';
                } elseif ($c == '@') {
                    $color = '#BBDEFB';
                } elseif ($c == '+') {
                    $color = '#C8E6C9';
                } elseif ($c == '-') {
                    $color = '#FFCDD2';
                }
                // Einrückung erhalten (HTML fasst Leerzeichen zusammen)
                $line = str_replace(["\t", ' '], ["\u{00A0}\u{00A0}\u{00A0}\u{00A0}", "\u{00A0}"], $line);
                $v = ['line' => $line];
                if ($color != '') {
                    $v['rowColor'] = $color;
                }
                $values[] = $v;
            }
        }
        return $values;
    }

    private function diffFile($from, $to, $fromLabel, $toLabel)
    {
        $sys = IPS_GetKernelPlatform();
        if (in_array($sys, ['Ubuntu', 'Raspberry Pi', 'Docker', 'Ubuntu (Docker)', 'Raspberry Pi (Docker)'])) {
            $cmd = 'diff -u --label ' . escapeshellarg($fromLabel) . ' --label ' . escapeshellarg($toLabel);
        } elseif ($sys == 'SymBox') {
            $cmd = 'diff -u';
        } else {
            return false;
        }
        $cmd .= ' ' . escapeshellarg($from) . ' ' . escapeshellarg($to);
        $out = [];
        exec($cmd, $out, $exitcode);
        if ($exitcode > 1) {
            $this->SendDebug(__FUNCTION__, 'cmd=' . $cmd . ' failed with exitcode=' . $exitcode, 0);
            return false;
        }
        return $out;
    }

    private function getDiffCommand()
    {
        $sys = IPS_GetKernelPlatform();
        switch ($sys) {
            case 'Ubuntu':
            case 'Raspberry Pi':
            case 'Docker':
            case 'Ubuntu (Docker)':
            case 'Raspberry Pi (Docker)':
                $diff_cmd = 'diff -ru';
                break;
            case 'SymBox':
                $diff_cmd = 'diff -r';
                break;
            default:
                $diff_cmd = '';
                break;
        }
        return $diff_cmd;
    }

    private function diffFiles($from, $to, &$diff)
    {
        $diff = '';
        $diff_cmd = $this->getDiffCommand();
        if ($diff_cmd == '') {
            $this->SendDebug(__FUNCTION__, 'no diff command available', 0);
            return false;
        }
        $cmd = $diff_cmd . ' ' . escapeshellarg($from) . ' ' . escapeshellarg($to);

        $_to = substr($to, strlen($this->getBasePath()) + 1);

        $time_start = microtime(true);
        $data = exec($cmd, $out, $exitcode);
        $duration = round(microtime(true) - $time_start, 2);

        if ($exitcode == 0) {
            $this->SendDebug(__FUNCTION__, $_to . ': equal', 0);
            $diff = '';
            return true;
        }
        if ($exitcode == 1) {
            $this->SendDebug(__FUNCTION__, $_to . ': differ', 0);
            $diff = implode(PHP_EOL, $out);
            return true;
        }
        $this->SendDebug(__FUNCTION__, 'from=' . $from . ', to=' . $to . ': faild with exitcode=' . $exitcode, 0);
        return false;
    }
}
