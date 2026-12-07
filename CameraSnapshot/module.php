<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/CameraSnapshotFetcher.php';

class CameraSnapshot extends IPSModule
{
    private const SOURCE_REOLINK = 0;
    private const SOURCE_HTTP = 1;
    private const SOURCE_RTSP = 2;

    private const FIRST_RUN_MS = 2000;
    private const MEDIA_IDENT = 'Snapshot';
    private const MEDIATYPE_IMAGE = 1;

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyInteger('Source', self::SOURCE_RTSP);

        // Reolink
        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyInteger('Port', 0);
        $this->RegisterPropertyBoolean('UseHttps', false);
        $this->RegisterPropertyInteger('Channel', 0);

        // HTTP address
        $this->RegisterPropertyString('Url', '');
        $this->RegisterPropertyInteger('AuthMode', CameraSnapshotFetcher::AUTH_NONE);

        // RTSP through ffmpeg
        $this->RegisterPropertyString('RtspUrl', '');
        $this->RegisterPropertyBoolean('RtspUseTcp', true);
        $this->RegisterPropertyString('FfmpegPath', 'ffmpeg');

        // Shared
        $this->RegisterPropertyString('User', '');
        $this->RegisterPropertyString('Password', '');
        $this->RegisterPropertyBoolean('VerifyCertificate', false);
        $this->RegisterPropertyInteger('IntervalSeconds', 60);
        $this->RegisterPropertyInteger('TimeoutSeconds', 10);

        $this->RegisterAttributeInteger('LastStatus', 0);

        $this->RegisterTimer('Refresh', 0, 'CAMSNAP_Refresh($_IPS[\'TARGET\']);');

        $this->EnsureOnlineProfile();
        $this->EnsureFetchProfile();
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->RegisterVariableBoolean('Online', 'Online', 'CameraSnapshot.Online', 10);
        $this->RegisterVariableInteger('LastImage', 'Last image', '~UnixTimestamp', 20);
        // A button in the WebFront, for cameras that are fetched only on request.
        $this->RegisterVariableInteger('Fetch', 'Fetch image', 'CameraSnapshot.Fetch', 30);
        $this->EnableAction('Fetch');
        $this->EnsureMedia();

        if (IPS_GetKernelRunlevel() != KR_READY) {
            $this->RegisterMessage(0, IPS_KERNELSTARTED);

            return;
        }

        if (!$this->ConfigurationComplete()) {
            $this->SetTimerInterval('Refresh', 0);
            $this->ChangeStatus(104);

            return;
        }

        $this->ChangeStatus(102);
        // Interval 0: no automatic fetching at all, only the button or CAMSNAP_Refresh.
        $this->SetTimerInterval('Refresh', $this->IntervalMilliseconds() > 0 ? self::FIRST_RUN_MS : 0);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        parent::MessageSink($TimeStamp, $SenderID, $Message, $Data);

        if ($Message == IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        }
    }

    /** Fetches one image now and stores it in the media object. */
    public function Refresh(): void
    {
        if (!$this->ConfigurationComplete()) {
            $this->SetTimerInterval('Refresh', 0);
            $this->ChangeStatus(104);

            return;
        }

        // No second run while this one is busy.
        $this->SetTimerInterval('Refresh', 0);
        try {
            $result = $this->Fetch();
            if ($result['status'] === CameraSnapshotFetcher::OK) {
                $this->Store($result['image']);
                $this->SendDebug('Fetch', $result['detail'], 0);
            } else {
                $this->SetValue('Online', false);
                $this->SendDebug('Fetch failed', $result['detail'], 0);
            }
            $this->ChangeStatus($result['status'], $result['detail']);
        } catch (Throwable $e) {
            $this->SetValue('Online', false);
            $message = CameraSnapshotFetcher::mask($e->getMessage(), $this->ReadPropertyString('Password'));
            $this->SendDebug('Fetch failed', get_class($e) . ': ' . $message, 0);
            $this->ChangeStatus(CameraSnapshotFetcher::UNREACHABLE, $message);
        } finally {
            if ($this->ConfigurationComplete()) {
                $this->SetTimerInterval('Refresh', $this->IntervalMilliseconds());
            }
        }
    }

    /** The form shows only the panel of the selected source. */
    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $source = $this->ReadPropertyInteger('Source');
        foreach ($form['elements'] as &$element) {
            foreach ($this->SourcePanels() as $panel => $panelSource) {
                if (($element['name'] ?? '') === $panel) {
                    $element['visible'] = $source === $panelSource;
                }
            }
        }
        unset($element);

        return json_encode($form);
    }

    /** Called by the Fetch button and by the form when the source is changed, before saving. */
    public function RequestAction($Ident, $Value)
    {
        if ($Ident === 'Fetch') {
            $this->Refresh();

            return;
        }
        if ($Ident !== 'Source') {
            throw new Exception('Invalid ident');
        }
        foreach ($this->SourcePanels() as $panel => $panelSource) {
            $this->UpdateFormField($panel, 'visible', (int) $Value === $panelSource);
        }
    }

    /** Text for the form button: version line of the configured ffmpeg. */
    public function CheckFfmpeg(): string
    {
        return CameraSnapshotFetcher::ffmpegVersion(trim($this->ReadPropertyString('FfmpegPath')) ?: 'ffmpeg');
    }

    // ------------------------------------------------------------ fetching

    private function Fetch(): array
    {
        $user = $this->ReadPropertyString('User');
        $password = $this->ReadPropertyString('Password');
        $timeout = max(1, $this->ReadPropertyInteger('TimeoutSeconds'));
        $verify = $this->ReadPropertyBoolean('VerifyCertificate');

        switch ($this->ReadPropertyInteger('Source')) {
            case self::SOURCE_REOLINK:
                $url = CameraSnapshotFetcher::buildReolinkUrl(
                    trim($this->ReadPropertyString('Host')),
                    $this->ReadPropertyInteger('Port'),
                    $this->ReadPropertyBoolean('UseHttps'),
                    $this->ReadPropertyInteger('Channel'),
                    $user,
                    $password,
                    bin2hex(random_bytes(6))
                );
                $this->SendDebug('Fetch', 'Reolink ' . CameraSnapshotFetcher::mask($url, $password), 0);

                return CameraSnapshotFetcher::fetchHttp($url, $timeout, $verify, CameraSnapshotFetcher::AUTH_NONE, '', '');

            case self::SOURCE_HTTP:
                $url = trim($this->ReadPropertyString('Url'));
                $this->SendDebug('Fetch', 'HTTP ' . CameraSnapshotFetcher::mask($url, $password), 0);

                return CameraSnapshotFetcher::fetchHttp($url, $timeout, $verify, $this->ReadPropertyInteger('AuthMode'), $user, $password);

            case self::SOURCE_RTSP:
                $url = CameraSnapshotFetcher::buildRtspUrl(trim($this->ReadPropertyString('RtspUrl')), $user, $password);
                $this->SendDebug('Fetch', 'RTSP ' . CameraSnapshotFetcher::mask($url, $password), 0);

                return CameraSnapshotFetcher::fetchRtsp(
                    trim($this->ReadPropertyString('FfmpegPath')) ?: 'ffmpeg',
                    $url,
                    $this->ReadPropertyBoolean('RtspUseTcp'),
                    $timeout,
                    $password
                );
        }

        return CameraSnapshotFetcher::result(104, 'Unknown source');
    }

    private function Store(string $image): void
    {
        $mediaId = $this->EnsureMedia();
        IPS_SetMediaContent($mediaId, base64_encode($image));
        $this->SetValue('LastImage', time());
        $this->SetValue('Online', true);
    }

    // ------------------------------------------------------------ configuration

    private function ConfigurationComplete(): bool
    {
        switch ($this->ReadPropertyInteger('Source')) {
            case self::SOURCE_REOLINK:
                return CameraSnapshotFetcher::isValidHost(trim($this->ReadPropertyString('Host')))
                    && $this->ReadPropertyString('User') !== '';
            case self::SOURCE_HTTP:
                return preg_match('#^https?://[^\s/]+#i', trim($this->ReadPropertyString('Url'))) === 1;
            case self::SOURCE_RTSP:
                return preg_match('#^rtsps?://[^\s/]+#i', trim($this->ReadPropertyString('RtspUrl'))) === 1;
        }

        return false;
    }

    /** Form panel name => source it belongs to. */
    private function SourcePanels(): array
    {
        return [
            'PanelReolink' => self::SOURCE_REOLINK,
            'PanelHttp' => self::SOURCE_HTTP,
            'PanelRtsp' => self::SOURCE_RTSP,
        ];
    }

    private function IntervalMilliseconds(): int
    {
        $seconds = $this->ReadPropertyInteger('IntervalSeconds');

        return $seconds <= 0 ? 0 : max(5, $seconds) * 1000;
    }

    // ------------------------------------------------------------ objects

    private function EnsureMedia(): int
    {
        $mediaId = @$this->GetIDForIdent(self::MEDIA_IDENT);
        if ($mediaId === false || !IPS_MediaExists($mediaId)) {
            $mediaId = IPS_CreateMedia(self::MEDIATYPE_IMAGE);
            IPS_SetParent($mediaId, $this->InstanceID);
            IPS_SetIdent($mediaId, self::MEDIA_IDENT);
            IPS_SetName($mediaId, 'Snapshot');
            IPS_SetPosition($mediaId, 5);
            IPS_SetMediaFile($mediaId, 'media/camerasnapshot_' . $this->InstanceID . '.jpg', false);
            IPS_SetMediaCached($mediaId, true);
        }

        return $mediaId;
    }

    private function EnsureOnlineProfile(): void
    {
        $name = 'CameraSnapshot.Online';
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, 0);
        }
        IPS_SetVariableProfileIcon($name, 'Camera');
        IPS_SetVariableProfileAssociation($name, 0, 'Offline', '', 0xFF0000);
        IPS_SetVariableProfileAssociation($name, 1, 'Online', '', 0x00FF00);
    }

    private function EnsureFetchProfile(): void
    {
        $name = 'CameraSnapshot.Fetch';
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, 1);
        }
        IPS_SetVariableProfileIcon($name, 'Camera');
        IPS_SetVariableProfileAssociation($name, 0, 'Fetch now', '', -1);
    }

    private function ChangeStatus(int $status, string $detail = ''): void
    {
        if ($this->GetStatus() !== $status) {
            $this->SetStatus($status);
        }
        // One log line per change, not one per failed run.
        if ($this->ReadAttributeInteger('LastStatus') !== $status) {
            $this->WriteAttributeInteger('LastStatus', $status);
            $this->LogMessage(trim(sprintf('Status %d %s', $status, $detail)), KL_MESSAGE);
        }
    }
}
