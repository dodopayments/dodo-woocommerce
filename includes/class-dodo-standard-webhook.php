<?php

class Dodo_Payments_Standard_Webhook
{
  private const SECRET_PREFIX = "whsec_";
  private const TOLERANCE = 5 * 60;
  private $secret;

  public function __construct($secret)
  {
    $secret = trim((string) $secret);
    if (substr($secret, 0, strlen(self::SECRET_PREFIX)) === self::SECRET_PREFIX) {
      $secret = substr($secret, strlen(self::SECRET_PREFIX));
    }

    // An empty key would make the HMAC key empty, and anyone can sign a
    // payload with an empty key. Refuse it, as the reference Standard Webhooks
    // libraries do ("Secret can't be empty").
    $decoded = base64_decode($secret);
    if ($decoded === false || $decoded === '') {
      throw new Exception("Webhook signing key is missing or invalid");
    }
    $this->secret = $decoded;
  }

  public static function fromRaw($secret)
  {
    if (!is_string($secret) || $secret === '') {
      throw new Exception("Webhook signing key is missing or invalid");
    }
    return new self(base64_encode($secret));
  }

  public function verify($payload, $headers)
  {
    if (
      isset($headers['webhook-id'])
      && isset($headers['webhook-timestamp'])
      && isset($headers['webhook-signature'])
    ) {
      $msgId = $headers['webhook-id'];
      $msgTimestamp = $headers['webhook-timestamp'];
      $msgSignature = $headers['webhook-signature'];
    } else {
      throw new Exception("Missing required headers");
    }


    $timestamp = self::verifyTimestamp($msgTimestamp);

    $signature = $this->sign($msgId, $timestamp, $payload);
    $expectedSignature = explode(',', $signature, 2)[1];

    $passedSignatures = explode(' ', $msgSignature);
    foreach ($passedSignatures as $versionedSignature) {
      $sigParts = explode(',', $versionedSignature, 2);
      if (count($sigParts) !== 2) {
        continue;
      }
      $version = $sigParts[0];
      $passedSignature = $sigParts[1];

      if (strcmp($version, "v1") !== 0) {
        continue;
      }

      if (hash_equals($expectedSignature, $passedSignature)) {
        return json_decode($payload, true);
      }
    }
    throw new Exception("No matching signature found");
  }

  public function sign($msgId, $timestamp, $payload)
  {
    $timestamp = (string) $timestamp;
    $is_positive_integer = self::isPositiveInteger($timestamp);
    if (!$is_positive_integer) {
      throw new Exception("Invalid timestamp");
    }
    $toSign = "{$msgId}.{$timestamp}.{$payload}";
    $hex_hash = hash_hmac('sha256', $toSign, $this->secret);
    $signature = base64_encode(pack('H*', $hex_hash));
    return "v1,{$signature}";
  }

  private function verifyTimestamp($timestampHeader)
  {
    $now = time();
    try {
      $timestamp = intval($timestampHeader, 10);
    } catch (\Exception $e) {
      throw new Exception("Invalid Signature Headers");
    }

    if ($timestamp < ($now - self::TOLERANCE)) {
      throw new Exception("Message timestamp too old");
    }
    if ($timestamp > ($now + self::TOLERANCE)) {
      throw new Exception("Message timestamp too new");
    }
    return $timestamp;
  }

  private function isPositiveInteger($v)
  {
    return is_numeric($v) && !is_float($v + 0) && (int) $v == $v && (int) $v > 0;
  }
}