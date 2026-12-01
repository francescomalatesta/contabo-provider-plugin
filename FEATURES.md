# Features

## Contabo account

Connect a Contabo account to Vito with the Client ID, Client Secret, API user and API password from the Contabo Customer Control Panel. Vito checks the credentials against Contabo before saving them, and keeps them encrypted.

## New servers on Contabo

Order a Contabo VPS from Vito's Create server form: pick one of the nine Contabo regions, a Cloud VPS, Cloud VPS Plus, VPS Storage or VDS product, Ubuntu or Debian, and a contract of 1, 12 or 24 months. Vito then waits for Contabo to activate the machine and installs it like any other server.

The form reminds that a Contabo VPS is a contract for the chosen period.

## Reusing a VPS you already pay for

Give the ID of an instance that is already in the Contabo account and Vito reinstalls it with the chosen operating system instead of ordering a new one, erasing its disk. This is also how a server whose installation failed is set up again without paying for a second contract.

## Waiting for activation

Vito waits up to 30 minutes for a new Contabo VPS, until Contabo's first-boot setup has finished and the package manager is free, so that its own installation does not collide with it. When Contabo reports that the machine needs someone to act (an error, account verification, pending payment, manual provisioning), the installation stops at once and the server log says what Contabo reported and how to continue.

## Keys-only SSH

Every VPS ordered or reinstalled from Vito refuses SSH password logins from its first boot, so the password-guessing bots that scan every new address get nowhere. Keys keep working, for Vito and for users.

## Removing a server

Deleting a server from Vito with "delete from provider" powers the VPS off and cancels its Contabo contract at the end of the current term, and removes the SSH key uploaded for it. If Contabo does not accept the cancellation, Vito notifies the user; the server is removed from Vito in any case.
