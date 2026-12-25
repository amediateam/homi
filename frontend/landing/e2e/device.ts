import { test } from "@playwright/test";

/** Whether the project is a touch phone (`landing-phone`, `landing-ios`), whatever its engine. */
export const onPhone = () => test.info().project.use.isMobile === true;

/** WebKit on a Mac has Safari's default: Tab alone passes links and buttons by, and Option+Tab stops at them. */
export const tabKey = () => test.info().project.use.browserName === "webkit" && process.platform === "darwin" ? "Alt+Tab" : "Tab";
