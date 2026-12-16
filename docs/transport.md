# Package downloads and report delivery

Local package scans work offline. Remote input retrieves one ZIP per HTTPS URL. A webhook receives the JSON report body. Email recipients receive the same report as a `joomchecker.json` attachment. Only the download step receives a package credential.

## Authenticated input

Set the following environment variables on the step that invokes JoomChecker. Keep the token in a GitHub secret or the calling process environment. Choose a read-only credential scoped to the package service.

```yaml
env:
  JOOMCHECKER_TRUSTED_HOSTS: packages.example.org
  JOOMCHECKER_TOKEN: ${{ secrets.PACKAGE_TOKEN }}
```

The default header is `Authorization: Bearer <token>`. To send a raw API key, set `JOOMCHECKER_AUTH_HEADER` to `X-API-Key`. Set `JOOMCHECKER_AUTH_SCHEME` to choose another prefix or an empty string to omit the prefix. Public downloads need no credential. Keep tokens out of URLs and CLI arguments.

When a download token is present, the initial destination must exactly match a comma-separated entry in `JOOMCHECKER_TRUSTED_HOSTS`. Use hostnames only, including the port for nonstandard HTTPS ports. For example, `packages.example.org,builds.example.org:8443` authorizes those two destinations. A hostname does not include its subdomains.

A download must return HTTP 200. The maximum compressed size is 128 MiB. JoomChecker follows up to five HTTPS redirects. It drops the credential on a change of host or port, including redirects to a separate storage service. Temporary downloads are removed when scanning finishes or fails.

## Webhook or HTTP API

Configure a trusted HTTPS report URL. The endpoint receives one POST with `Content-Type: application/json` and should return HTTP 2xx. The response body is discarded. Redirects fail delivery. The response body limit is 1 MiB. For a protected endpoint use separate report credentials.

```yaml
env:
  JOOMCHECKER_REPORT_TOKEN: ${{ secrets.REPORT_TOKEN }}
  JOOMCHECKER_REPORT_HEADER: X-API-Key
```

`JOOMCHECKER_REPORT_HEADER` and `JOOMCHECKER_REPORT_SCHEME` follow the same defaults as the download header and scheme. Report authentication applies to the configured report URL. Keep that URL and any email recipients under the workflow owner's control. A report can contain internal extension names and file paths.

## HTTPS destinations and trust

JoomChecker checks resolved addresses before connecting and pins them for each transfer. Requests bypass proxy environment variables. The connection timeout is 15 seconds. Each request has a 120-second limit.

To use an internal HTTPS server, explicitly list its authority in `JOOMCHECKER_PRIVATE_HOSTS`. It uses the same list format as `JOOMCHECKER_TRUSTED_HOSTS`. A private download that needs credentials belongs in both lists. Cross-origin redirects cannot opt into private access.

TLS verification is mandatory. Use `JOOMCHECKER_CA_FILE` to supply a trusted PEM CA bundle for HTTPS and SMTP services using an internal CA. Include any public CAs needed by other destinations. Store this file outside the package being checked.

## Email

Provide the sender address and a Symfony Mailer SMTP DSN through the environment.

```yaml
env:
  JOOMCHECKER_MAIL_FROM: ci@example.org
  JOOMCHECKER_MAILER_DSN: ${{ secrets.JOOMCHECKER_MAILER_DSN }}
```

Use `smtps://user:password@smtp.example.org:465` for implicit TLS or `smtp://user:password@smtp.example.org:587` for mandatory STARTTLS. Percent-encode reserved characters in the username and password. The corresponding default ports are 465 and 587. Omit query parameters. Supply one recipient address or a comma-separated list of addresses. The SMTP server is configured independently of HTTPS host lists.

## PHP integration

After loading Composer's autoloader, use `Octoleo\JoomChecker\Transport\Transport`. Its `download($url, $consume)` method passes an absolute ZIP path to the callback and returns the callback's result. Read the archive inside the callback. The methods `post($url, $json)` and `email($to, $json)` take a serialized JSON report and throw `RuntimeException` if delivery fails.
