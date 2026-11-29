import { StrictMode } from "react";
import { createRoot } from "react-dom/client";
import GlassyDashboard from "@/components/ui/glassy-dashboard";
import "./index.css";

/**
 * Mounts the glassy dashboard into #cora-glassy-root.
 *
 * The PHP page passes the company name and the colour theme as data attributes:
 *   <div id="cora-glassy-root" data-workspace="Acme MFI" data-theme="light"></div>
 */
const node = document.getElementById("cora-glassy-root");

if (node) {
  const workspace = node.dataset.workspace?.trim() || "CORA";
  const theme = node.dataset.theme === "dark" ? "dark" : "light";
  const background = node.dataset.background?.trim() || "assets/glassy/scene.jpg";

  createRoot(node).render(
    <StrictMode>
      <GlassyDashboard
        workspaceName={workspace}
        initialTheme={theme}
        backgroundImage={background}
        panelFrost={12}
      />
    </StrictMode>,
  );
}
