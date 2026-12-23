"use client";

import { useEffect, useRef } from "react";
import QRCode from "qrcode";

/**
 * Renders a QR code in the browser. Never send secrets (e.g. a 2FA
 * otpauth:// URL) to a third-party QR image service.
 */
export function QrCode({ value, size = 160, label }: { value: string; size?: number; label: string }) {
  const canvasRef = useRef<HTMLCanvasElement>(null);

  useEffect(() => {
    if (!canvasRef.current) return;
    QRCode.toCanvas(canvasRef.current, value, { width: size, margin: 1, errorCorrectionLevel: "M" }).catch(() => {
      /* invalid input: leave the canvas empty, the manual key is shown too */
    });
  }, [value, size]);

  return <canvas ref={canvasRef} width={size} height={size} role="img" aria-label={label} />;
}
