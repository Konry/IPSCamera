# IPSCamera

IP-Symcon library with one module, **Camera Snapshot**. Create one instance per camera. Each instance keeps the
latest still image of its camera in an image media object, so the picture is always there without opening the
camera app.

## Sources

| Source | What it does | Needs |
| --- | --- | --- |
| Reolink | Asks the camera's snapshot interface (`cmd=Snap`) for a JPEG | Host, user, password |
| HTTP address | Downloads a JPEG from any address, optionally with Basic or Digest login | Image address |
| RTSP (ffmpeg) | Lets ffmpeg grab one frame from an RTSP stream | ffmpeg on the machine that runs Symcon |

Reolink battery cameras and some older models have no snapshot interface. Use RTSP for those if the camera offers it.

## Setup

1. Module Control: add `https://github.com/Konry/IPSCamera`.
2. Add an instance of **Camera Snapshot** (manufacturer JP) for each camera and give it the camera's name.
3. Pick the source (new instances start with RTSP), fill in the panel that is shown for it and the login, set the
   interval, apply. The form shows only the panel of the selected source.

The instance creates:

- a media object **Snapshot** (JPEG image), the current picture
- **Online**, true while the last fetch worked
- **Last image**, the time of the last successful fetch
- **Fetch image**, a button for the WebFront that fetches one image right now

If a fetch fails, the old picture stays and the instance status shows why. A status change is logged once, not on
every failed run.

## Settings

| Setting | Meaning |
| --- | --- |
| Host, Port, HTTPS, Channel | Reolink camera. Port 0 means 80, or 443 with HTTPS. Channel 0 is the first channel. |
| Image address, Login method | Any HTTP(S) address that returns a JPEG. Redirects are not followed. |
| Stream address, Use TCP, ffmpeg program | RTSP address without login (the login below is added), TCP transport, path of ffmpeg. |
| User, Password | Used by all three sources. The password is stored only in the instance configuration. |
| Interval | Seconds between fetches, at least 5. **0 means only on request**: no automatic fetching, an image is fetched when the **Fetch image** button is pressed or `CAMSNAP_Refresh($id)` is called. For battery cameras. |
| Timeout | Seconds to wait for one fetch. |
| Verify certificate | Only for HTTPS. Cameras usually have their own certificate, so this is off by default. |

## Things to know

- Reolink's snapshot interface takes the login in the address, so with plain HTTP the login travels unencrypted
  inside the local network. Switch on HTTPS if the camera has it.
- ffmpeg gets the stream address, with login, as a program argument. While it runs, other users on the Symcon
  machine can see it in the process list.
- Debug output and log lines never contain the password.
- Symcon also has a built-in **Image Grabber** that loads an image from an address. Use that if you only need a
  plain HTTP picture and none of the extras here.

## Status codes

| Code | Meaning |
| --- | --- |
| 102 | Active |
| 104 | Camera is not configured |
| 201 | Camera not reachable (also timeouts and HTTP errors) |
| 202 | Login refused |
| 203 | Answer is not an image |
| 204 | ffmpeg cannot be started |

## Functions

- `CAMSNAP_Refresh(int $InstanceID)` fetches one image now.
- `CAMSNAP_CheckFfmpeg(int $InstanceID)` returns the version line of the configured ffmpeg.

## License

MIT
