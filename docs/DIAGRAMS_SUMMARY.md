# System Design Document - Diagrams Summary

This document lists all the Mermaid diagrams included in the System Design Document. All diagrams will render automatically on GitHub.

## Included Diagrams

### 1. High-Level Architecture Diagram

**Location:** Section 2.1  
**Type:** Component Architecture  
**Shows:** Complete system architecture from client to database, including middleware stack, controllers, services, and data stores.

### 2. Appointment Booking Flow (Happy Path)

**Location:** Section 4.1  
**Type:** Sequence Diagram  
**Shows:** Step-by-step flow of a successful appointment booking, including middleware processing, validation, transaction handling, and cache invalidation.

### 3. Availability Query Flow (Cached)

**Location:** Section 4.2  
**Type:** Sequence Diagram  
**Shows:** How availability queries work with Redis caching, demonstrating both cache hit and cache miss scenarios.

### 4. Concurrent Booking Conflict Resolution

**Location:** Section 4.3  
**Type:** Sequence Diagram  
**Shows:** How the system handles two clients attempting to book the same slot simultaneously using pessimistic locking.

### 5. Entity Relationship Diagram (ERD)

**Location:** Section 6.1  
**Type:** Entity Relationship Diagram  
**Shows:** Complete database schema with all tables, relationships, foreign keys, and key constraints. Includes detailed field definitions.

### 6. AI-Assisted Development Workflow

**Location:** Section 11.5  
**Type:** Flowchart  
**Shows:** Iterative refinement process for human-AI collaboration, including decision points and feedback loops.

## Viewing the Diagrams

### On GitHub

All diagrams will render automatically when viewing the `SYSTEM_DESIGN_DOCUMENT.md` file on GitHub. No additional tools required.

### Locally

To view Mermaid diagrams locally, you can use:

1. **VS Code Extensions:**
    - Markdown Preview Mermaid Support
    - Mermaid Markdown Syntax Highlighting

2. **Online Editors:**
    - [Mermaid Live Editor](https://mermaid.live/)
    - Copy/paste diagram code to visualize and edit

3. **Command Line:**
    ```bash
    npm install -g @mermaid-js/mermaid-cli
    mmdc -i SYSTEM_DESIGN_DOCUMENT.md -o output.pdf
    ```

## Diagram Syntax

All diagrams use Mermaid syntax, which is:

- Version control friendly (plain text)
- Easy to update and maintain
- Automatically rendered on GitHub, GitLab, and many documentation platforms
- Supports multiple diagram types (flowcharts, sequence diagrams, ERDs, etc.)

## Customization

To modify any diagram:

1. Locate the diagram in `SYSTEM_DESIGN_DOCUMENT.md`
2. Edit the Mermaid code within the triple backticks
3. Preview changes using a Mermaid-compatible viewer
4. Commit changes - GitHub will render the updated diagram

## Additional Resources

- [Mermaid Documentation](https://mermaid.js.org/)
- [Mermaid Syntax Reference](https://mermaid.js.org/intro/syntax-reference.html)
- [GitHub Mermaid Support](https://github.blog/2022-02-14-include-diagrams-markdown-files-mermaid/)
