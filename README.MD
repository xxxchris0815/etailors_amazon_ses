# Mautic AWS SES Plugin with SNS Callback

This plugin provides integration between [Mautic 5, 6 and 7](https://www.mautic.org) and [Amazon SES](https://aws.amazon.com/ses/) for sending emails through AWS. It also integrates with [Amazon SNS](https://aws.amazon.com/sns/) for handling email feedback such as bounces and complaints via callbacks. (PHP >= 8.1 required; Note: Mautic 7 itself requires PHP 8.2)

This is a custom plugin inspired by the structure of:
- [mabumusa1/ses-plugin](https://github.com/mabumusa1/ses-plugin)
- [ts-navghane/sparkpost-plugin](https://github.com/ts-navghane/sparkpost-plugin)

Feel free to suggest improvements or provide feedback — this is my first Mautic plugin and community contributions are welcome.

---

## Features
- Send emails through Amazon SES using the API.
- Support for setting AWS regions and optional custom rate limits in the DSN.
- Integration with Amazon SNS to process bounces and complaints via callback.
- Built-in **rate limiting** to honor SES sending quotas.
- Dynamic **batch size** matching the current SES max send rate.
- Auto-fetch and cache your SES sending quota.
- Manual override of rate limit with `ratelimit` DSN option.
- Configurable AWS SES HTTP timeouts with `connect_timeout` and `timeout` DSN options.
- Optional retry handling for partial email failures.

---

## Installation

### 1. Download and Install the Plugin

#### Install manual

1. Download or clone the repository to your Mautic plugins directory:

   ```bash
   cd /path/to/your/mautic/plugins
   git clone https://github.com/yourusername/mautic-aws-ses-plugin.git AmazonSesBundle
   ```

2. Clear Mautic’s cache:
   
   ```bash
   php /path/to/mautic/bin/console cache:clear
   ```

3. Go to **Mautic Settings > Plugins** and click the “Install/Update Plugins” button.

---

#### Install via Composer

If you prefer installing via Composer, run the following command from your Mautic root directory:

```bash
composer require etailors/mautic-amazon-ses:^1.0 -W 
```
Version number 

Then clear the cache and reload the plugins:

```bash
rm -rf var/cache/*
php bin/console mautic:plugins:reload
```

> **Note:**  
> The plugin will automatically install into `plugins/AmazonSesBundle`.

---

### 2. Configure Amazon SES Settings

1. In Mautic, navigate to **Settings > Email Settings**.
2. Select the newly installed **AWS SES** option.
3. In the **DSN** field, enter your connection string in the following format:

   ```text
   mautic+ses+api://<AWS_ACCESS_KEY>:<AWS_SECRET_KEY>@default?region=<AWS_REGION>&ratelimit=14&connect_timeout=5&timeout=60&sns_topic_arn=<SNS_TOPIC_ARN>
   ```

   - Replace `<AWS_ACCESS_KEY>` and `<AWS_SECRET_KEY>` with your AWS credentials.
   - Replace `<AWS_REGION>` with your AWS region (e.g., `us-east-1`).
   - Optionally set `ratelimit` to override the SES max send rate manually.
   - Optionally set `connect_timeout` to override the maximum time in seconds to connect to AWS SES. Default: `5`.
   - Optionally set `timeout` to override the maximum total time in seconds for an AWS SES HTTP request. Default: `60`.
   - Set `sns_topic_arn` to an SNS topic ARN used for feedback. The callback
     fails closed when no allowed topic is configured. Further topics can be
     added as `amazon_ses_sns_topic_arns` in Mautic's local configuration.
     Topics from the DSN and from that setting are both accepted.

4. Set the region in the `options` parameter, for example:

   ```text
   Label: region   Value: eu-west-1
   ```

![Amazon SES Integration](https://github.com/pm-pmaas/etailors_amazon_ses/blob/1.0.1/Assets/img/mautic-ses-dsn.png)

---

### 3. AWS SES Configuration

1. Ensure that you have verified your domain and email addresses in AWS SES.
2. Set up the appropriate IAM user with permissions to send emails via SES.  
   **Please make sure you create a new IAM user directly via IAM instead of upgrading an SMTP user with the permission: sending via SES API.**

   There are known issues when upgrading SMTP-only users — see: [issue #28](https://github.com/pm-pmaas/etailors_amazon_ses/issues/28).

Your IAM user must have permission to send and get account limits. Here’s an example policy:

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Sid": "AllowSesSendingAndQuota",
      "Effect": "Allow",
      "Action": [
        "ses:SendEmail",
        "ses:SendRawEmail",
        "ses:GetSendQuota"
      ],
      "Resource": [
        "arn:aws:ses:<region>:<account id>:identity/*",
        "arn:aws:ses:<region>:<account id>:configuration-set/*"
      ]
    }
  ]
}
```

---

### 4. Available Regions

```
af-south-1
ap-northeast-1
ap-northeast-2
ap-south-1
ap-southeast-1
ap-southeast-2
ca-central-1
eu-central-1
eu-north-1
eu-west-1
eu-west-2
eu-west-3
sa-east-1
us-east-1
us-east-2
us-gov-west-1
us-west-1
us-west-2
```

---

## SNS Callback Configuration

To receive feedback from Amazon SES regarding bounces and complaints, you need to set up Amazon SNS.

1. Go to your [Amazon SNS Dashboard](https://console.aws.amazon.com/sns/v3/home).
2. Create a new **Topic** (or use an existing one) for SES feedback.
3. Subscribe to this topic with an **HTTPS endpoint** using the following URL:

   ```text
   https://<your-mautic-instance-url>/mailer/callback
   ```

4. Ensure your topic sends notifications for bounces, complaints, and delivery status.
5. Ensure every topic ARN that should be accepted is configured, either as
   `sns_topic_arn` in the mailer DSN or as `amazon_ses_sns_topic_arns` in the
   local configuration. The plugin verifies the AWS signature and topic before
   processing any callback.
6. For classic identity-based SNS notifications, enable **Include original headers** for bounce and complaint notifications on the verified SES identity. Mautic uses the `X-EMAIL-ID` header to attribute feedback to the email statistics. Configuration-set event publishing can use the `X-EMAIL-ID` message tag added by this plugin instead.
7. Test your callback configuration by sending test emails and reviewing Mautic logs to verify feedback is processed correctly.

---

## Opens and clicks

Amazon SES can publish `Open` and `Click` events to the same `/mailer/callback` endpoint. Mautic does not rewrite links (`disable_trackable_urls` can stay enabled). The plugin stores the events SES already tracked.

1. Leave **Store SES opens and clicks** off until the topic is allowed and a test event succeeds.
2. Add the open/click topic ARN to **Allowed Amazon SNS topic ARNs**. Existing DSN topics stay allowed.
3. Subscribe that SNS topic to `https://<your-mautic-instance-url>/mailer/callback` with standard JSON delivery, not raw message delivery.
4. Set **Store SES opens and clicks** to Yes. Put the same value in every Mautic `local.php`, including the container that sends mail. The configuration screen writes only the file of the container that served the request.
5. Clear the cache and reload plugins. Version `1.0.47` creates `amazon_ses_engagement_events`. Version `1.0.48` adds `event_key` so one SES open or click is counted once:

   ```bash
   rm -rf var/cache/*
   php bin/console mautic:plugins:reload
   ```

While the switch is on, the transport removes Mautic's `/email/<hash>.gif` tracking pixel from mail it hands to SES. Opens then come from SES. Mail already sent with the pixel can still count one pixel open and one SES open in `open_count`; the unique read flag stays single.

Only events with `isBotEvent` of `Unlikely` are stored. `Likely` and missing values are acknowledged and skipped. Clicks on `/email/unsubscribe`, `mailto:` links, `/email/view` and the tracking pixel are not added to the click table: Mautic records those when the recipient actually opens the unsubscribe or browser view. A repeated SNS `MessageId` is stored once. The same SES open or click published again with a different SNS `MessageId` is stored with skip reason `duplicate` and does not increase `open_count` or `page_hits`. Incomplete events and events that cannot be matched to one `email_stats` row are logged without the recipient address and are not guessed. A storage failure answers `503` so SNS can retry; the deduplication row is rolled back first.

To turn the feature off without deploying code, set the switch back to No in every `local.php` and clear the cache. Already stored opens and clicks remain until restored from a database backup.

---

## Batch Limit & Throttling

To avoid exceeding SES rate limits, this plugin automatically:

- Caches the current `maxSendRate` returned by AWS SES.
- Dynamically adjusts the batch size to match that rate.
- Throttles outgoing email API calls using `usleep()`.
- Allows overriding the send rate via `ratelimit` DSN option.

This prevents common errors like `TooManyRequests` while maximizing throughput.

---

## Debugging

- To troubleshoot email sending or SNS callback issues, check Mautic’s logs:

  ```
  /path/to/mautic/var/logs
  ```

- You can also monitor SES and SNS performance in **Amazon CloudWatch**.

---

## Contributions & Feedback

This is my first Mautic plugin, so I’m open to any feedback or improvements.  
Feel free to open an issue or submit a pull request if you find a bug or have a feature request!

---

## License

This project is licensed under the MIT License — see the [LICENSE](LICENSE) file for details.

---

## Changelog

See [CHANGELOG.md](CHANGELOG.md) for release notes. Version 1.0.31 maintains compatibility with PHP 8.1 for Mautic 6 users, while supporting Mautic 7 (which requires PHP 8.2).
