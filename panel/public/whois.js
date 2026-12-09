/*
 * Adapted from Namingo Registrar's FOSSBilling Whois module.
 * Copyright (c) 2023-2026 Taras Kondratyuk
 * Copyright (c) 2025-2026 Namingo contributors
 * Copyright (c) 2026 Terbora Ltd.
 * SPDX-License-Identifier: Apache-2.0
 * Modified to format a server-rendered RDAP response without inserting HTML.
 */
(() => {
    'use strict';

    /**
     * Flattens the "entities" field.
     * The RDAP JSON sometimes nests arrays of entities.
     */
    function flattenEntities(entities) {
      let flat = [];
      entities.forEach(item => {
        if (Array.isArray(item)) {
          flat = flat.concat(flattenEntities(item));
        } else if (typeof item === "object" && item !== null) {
          flat.push(item);
          // If an entity contains a nested entities array (for example, abuse contacts inside registrar)
          if (item.entities && Array.isArray(item.entities)) {
            flat = flat.concat(flattenEntities(item.entities));
          }
        }
      });
      return flat;
    }

    /**
     * Helper to extract a vCard field value by key from a vcardArray.
     */
    function getVCardValue(vcardArray, key) {
      if (!vcardArray || vcardArray.length < 2) return null;
      const props = vcardArray[1];
      const field = Array.isArray(props) ? props.find(item => Array.isArray(item) && item[0] === key) : null;
      return field ? field[3] : null;
    }

    /**
     * Main parser: Takes the RDAP JSON object and returns a WHOIS-style text output.
     */
    function parseRDAP(data) {
      let output = "";

      // Domain basic details
      output += `Domain Name: ${(data.ldhName || "N/A").toUpperCase()}\n`;
      output += `Domain ID: ${data.handle || "N/A"}\n\n`;

      // Domain status
      if (data.status && data.status.length) {
        output += "Status:\n";
        data.status.forEach(s => {
          output += `  - ${s}\n`;
        });
        output += "\n";
      }

      // Events (e.g., registration, expiration, last update)
      if (data.events && data.events.length) {
        output += "Events:\n";
        data.events.forEach(event => {
          // Capitalize event action for display
          const action = event.eventAction.charAt(0).toUpperCase() + event.eventAction.slice(1);
          output += `  ${action}: ${event.eventDate}\n`;
        });
        output += "\n";
      }

      // Nameservers
      if (data.nameservers && data.nameservers.length) {
        output += "Nameservers:\n";
        data.nameservers.forEach(ns => {
          output += `  - ${ns.ldhName || "N/A"}\n`;
        });
        output += "\n";
      }

      // Secure DNS info
      if (data.secureDNS) {
        output += "Secure DNS:\n";
        output += `  Zone Signed: ${data.secureDNS.zoneSigned}\n`;
        output += `  Delegation Signed: ${data.secureDNS.delegationSigned}\n\n`;
      }

      // Flatten all entities (registrar, registrant, admin, tech, billing, etc.)
      let allEntities = data.entities ? flattenEntities(data.entities) : [];

      // Registrar
      const registrar = allEntities.find(ent => ent.roles && ent.roles.includes("registrar"));
      if (registrar) {
        const regName = getVCardValue(registrar.vcardArray, "fn") || "N/A";
        output += `Registrar: ${regName}\n`;

        let ianaId = "";
        if (registrar.publicIds && Array.isArray(registrar.publicIds)) {
          const ianaObj = registrar.publicIds.find(pub => pub.type === "IANA Registrar ID");
          if (ianaObj) {
            ianaId = ianaObj.identifier;
          }
        }
        output += `IANA ID: ${ianaId}\n\n`;

        // Look for nested abuse contact within the registrar entity
        if (registrar.entities && Array.isArray(registrar.entities)) {
          const abuseContact = flattenEntities(registrar.entities).find(ent => ent.roles && ent.roles.includes("abuse"));
          if (abuseContact) {
            const abuseName = getVCardValue(abuseContact.vcardArray, "fn") || "N/A";
            const abuseEmail = getVCardValue(abuseContact.vcardArray, "email") || "N/A";
            const abuseTel = getVCardValue(abuseContact.vcardArray, "tel") || "N/A";
            output += "Registrar Abuse Contact:\n";
            output += `  Name: ${abuseName}\n`;
            output += `  Email: ${abuseEmail}\n`;
            output += `  Phone: ${abuseTel}\n`;
          }
        }
        output += "\n";
      }

      // Process other roles: registrant, admin, tech, billing
      const rolesToShow = ["registrant", "admin", "tech", "billing"];
      rolesToShow.forEach(role => {
        // Filter entities by role
        const ents = allEntities.filter(ent => ent.roles && ent.roles.includes(role));
        if (ents.length) {
          ents.forEach(ent => {
            const name = getVCardValue(ent.vcardArray, "fn") || "N/A";
            output += `${role.charAt(0).toUpperCase() + role.slice(1)} Contact: ${name}\n`;
            output += `  Handle: ${ent.handle || "N/A"}\n`;
            // Optionally, include organization and address if available
            const org = getVCardValue(ent.vcardArray, "org");
            if (org) {
              output += `  Organization: ${org}\n`;
            }
            // You can add more fields as needed (e.g., email, phone)
            const email = getVCardValue(ent.vcardArray, "email");
            if (email) {
              output += `  Email: ${email}\n`;
            }
            const tel = getVCardValue(ent.vcardArray, "tel");
            if (tel) {
              output += `  Phone: ${tel}\n`;
            }
            const address = getVCardValue(ent.vcardArray, "adr");
            if (address) {
              // Since the address is an array, filter out any empty parts and join them
              const addrStr = Array.isArray(address) ? address.flat(Infinity).filter(part => typeof part === 'string' && part.trim()).join(', ') : address;
              output += `  Address: ${addrStr}\n`;
            }
            output += "\n";
          });
        }
      });

      // Notices
      if (data.notices && data.notices.length) {
        output += "Notices:\n";
        data.notices.forEach(notice => {
          if (notice.title) {
            output += `  ${notice.title}\n`;
          }
          if (notice.description && Array.isArray(notice.description)) {
            notice.description.forEach(desc => {
              output += `    ${desc}\n`;
            });
          }
          output += "\n";
        });
      }

      return output;
    }

    const raw = document.getElementById('rdap-json');
    const result = document.getElementById('rdap-result');
    if (raw && result) {
        try {
            const data = JSON.parse(raw.textContent);
            result.textContent = parseRDAP(data);
            result.hidden = false;
            document.getElementById('rdap-details').open = false;
        } catch {
            // The complete, escaped JSON remains readable even for unusual RDAP extensions.
        }
    }
})();
